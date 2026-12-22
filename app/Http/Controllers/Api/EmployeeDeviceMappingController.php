<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\EmployeeDeviceMapping;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EmployeeDeviceMappingController extends Controller
{
    protected AuditService $auditService;

    public function __construct(AuditService $auditService)
    {
        $this->auditService = $auditService;
    }

    protected function authorizeMappingAccess($user): ?JsonResponse
    {
        if (!$user || $user->isEmployee()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized: Only administrators and HR managers can manage employee device mappings.',
            ], 403);
        }
        return null;
    }

    protected function normalizeDeviceCode(?string $code): string
    {
        $clean = strtoupper(trim((string) $code));
        return $clean !== '' ? $clean : 'DEFAULT';
    }

    protected function normalizeDeviceEmployeeId(?string $id): string
    {
        return trim((string) $id);
    }

    public function index(Request $request): JsonResponse
    {
        if ($err = $this->authorizeMappingAccess($request->user())) {
            return $err;
        }

        $deviceCode = $request->query('device_code');
        $search = trim((string) $request->query('search', ''));
        $status = $request->query('status', 'all');

        $query = EmployeeDeviceMapping::with(['employee.firm', 'creator', 'updater'])
            ->whereHas('employee', fn ($eq) => $eq->attendanceEligible())
            ->orderBy('device_code')
            ->orderBy('device_employee_id');

        if ($deviceCode && $deviceCode !== 'all') {
            $query->where('device_code', $this->normalizeDeviceCode($deviceCode));
        }

        if ($status === 'active') {
            $query->where('is_active', true);
        } elseif ($status === 'inactive') {
            $query->where('is_active', false);
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('device_employee_id', 'like', "%{$search}%")
                    ->orWhere('device_code', 'like', "%{$search}%")
                    ->orWhere('device_name', 'like', "%{$search}%")
                    ->orWhereHas('employee', function ($eq) use ($search) {
                        $eq->where('name', 'like', "%{$search}%")
                            ->orWhere('emp_code', 'like', "%{$search}%")
                            ->orWhere('department', 'like', "%{$search}%");
                    });
            });
        }

        $mappings = $query->get();

        $devices = EmployeeDeviceMapping::whereHas('employee', fn ($eq) => $eq->attendanceEligible())
            ->selectRaw('device_code, MAX(device_name) as device_name, COUNT(*) as mappings_count')
            ->groupBy('device_code')
            ->orderBy('device_code')
            ->get();

        if (!$devices->contains('device_code', 'DEFAULT')) {
            $devices->prepend((object) [
                'device_code' => 'DEFAULT',
                'device_name' => 'Default ZKT Device',
                'mappings_count' => 0,
            ]);
        }

        $employees = Employee::attendanceEligible()
            ->with(['firm:id,name', 'deviceMappings'])
            ->orderBy('name')
            ->get(['id', 'emp_code', 'name', 'department', 'designation', 'firm_id']);

        return response()->json([
            'status' => 'success',
            'success' => true,
            'data' => $mappings,
            'devices' => $devices,
            'employees' => $employees,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $authUser = $request->user();
        if ($err = $this->authorizeMappingAccess($authUser)) {
            return $err;
        }

        $validated = $request->validate([
            'employee_id' => 'required|exists:employees,id',
            'device_code' => 'nullable|string|max:100',
            'device_name' => 'nullable|string|max:120',
            'device_employee_id' => 'required|string|max:100',
            'source_type' => 'nullable|string|max:50',
            'is_active' => 'nullable|boolean',
            'notes' => 'nullable|string|max:255',
        ]);

        $deviceCode = $this->normalizeDeviceCode($validated['device_code'] ?? 'DEFAULT');
        $deviceEmpId = $this->normalizeDeviceEmployeeId($validated['device_employee_id']);

        if ($deviceEmpId === '') {
            return response()->json([
                'status' => 'error',
                'message' => 'ZKT Device Employee ID cannot be empty.',
            ], 422);
        }

        $emp = Employee::with('user')->findOrFail($validated['employee_id']);

        if ($emp->isAttendanceExempt()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Super Admin users are exempt from attendance tracking and cannot be included in ZKT device mapping.',
            ], 422);
        }

        // Prevent duplicate device employee IDs within the same device (case-insensitive check)
        $duplicateDeviceId = EmployeeDeviceMapping::with('employee')
            ->where('device_code', $deviceCode)
            ->whereRaw('LOWER(device_employee_id) = ?', [mb_strtolower($deviceEmpId)])
            ->first();

        if ($duplicateDeviceId) {
            $owner = $duplicateDeviceId->employee;
            $ownerLabel = $owner ? "{$owner->name} ({$owner->emp_code})" : "Employee #{$duplicateDeviceId->employee_id}";
            return response()->json([
                'status' => 'error',
                'message' => "Duplicate ZKT Device Employee ID '{$deviceEmpId}' on device '{$deviceCode}'. Already assigned to {$ownerLabel}.",
            ], 422);
        }

        // Prevent duplicate mapping for the same CRM employee on the same device
        $duplicateEmployeeMapping = EmployeeDeviceMapping::where('employee_id', $emp->id)
            ->where('device_code', $deviceCode)
            ->first();

        if ($duplicateEmployeeMapping) {
            return response()->json([
                'status' => 'error',
                'message' => "{$emp->name} ({$emp->emp_code}) is already mapped on device '{$deviceCode}' with Device ID '{$duplicateEmployeeMapping->device_employee_id}'. Please edit the existing mapping instead.",
            ], 422);
        }

        $mapping = EmployeeDeviceMapping::create([
            'employee_id' => $emp->id,
            'device_code' => $deviceCode,
            'device_name' => trim((string) ($validated['device_name'] ?? '')) ?: ($deviceCode === 'DEFAULT' ? 'Default ZKT Device' : $deviceCode),
            'device_employee_id' => $deviceEmpId,
            'source_type' => $validated['source_type'] ?? 'zkteco_excel',
            'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : true,
            'notes' => $validated['notes'] ?? null,
            'created_by' => $authUser->id,
            'updated_by' => $authUser->id,
        ]);

        $mapping->load(['employee.firm', 'creator', 'updater']);

        $this->auditService->log(
            'Device Mapping Created',
            'User Management',
            "Mapped CRM Employee {$emp->name} ({$emp->emp_code}) to ZKT Device ID '{$deviceEmpId}' on device '{$deviceCode}'.",
            $authUser,
            null,
            $mapping->toArray(),
            $request->ip()
        );

        return response()->json([
            'status' => 'success',
            'success' => true,
            'message' => "Mapped {$emp->name} ({$emp->emp_code}) to ZKT ID '{$deviceEmpId}'.",
            'data' => $mapping,
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $authUser = $request->user();
        if ($err = $this->authorizeMappingAccess($authUser)) {
            return $err;
        }

        $mapping = EmployeeDeviceMapping::with('employee')->findOrFail($id);
        $before = $mapping->toArray();

        $validated = $request->validate([
            'employee_id' => 'sometimes|required|exists:employees,id',
            'device_code' => 'nullable|string|max:100',
            'device_name' => 'nullable|string|max:120',
            'device_employee_id' => 'required|string|max:100',
            'source_type' => 'nullable|string|max:50',
            'is_active' => 'nullable|boolean',
            'notes' => 'nullable|string|max:255',
        ]);

        $employeeId = (int) ($validated['employee_id'] ?? $mapping->employee_id);
        $deviceCode = $this->normalizeDeviceCode($validated['device_code'] ?? $mapping->device_code);
        $deviceEmpId = $this->normalizeDeviceEmployeeId($validated['device_employee_id']);

        if ($deviceEmpId === '') {
            return response()->json([
                'status' => 'error',
                'message' => 'ZKT Device Employee ID cannot be empty.',
            ], 422);
        }

        $emp = Employee::with('user')->findOrFail($employeeId);

        if ($emp->isAttendanceExempt()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Super Admin users are exempt from attendance tracking and cannot be included in ZKT device mapping.',
            ], 422);
        }

        $duplicateDeviceId = EmployeeDeviceMapping::with('employee')
            ->where('id', '!=', $mapping->id)
            ->where('device_code', $deviceCode)
            ->whereRaw('LOWER(device_employee_id) = ?', [mb_strtolower($deviceEmpId)])
            ->first();

        if ($duplicateDeviceId) {
            $owner = $duplicateDeviceId->employee;
            $ownerLabel = $owner ? "{$owner->name} ({$owner->emp_code})" : "Employee #{$duplicateDeviceId->employee_id}";
            return response()->json([
                'status' => 'error',
                'message' => "Duplicate ZKT Device Employee ID '{$deviceEmpId}' on device '{$deviceCode}'. Already assigned to {$ownerLabel}.",
            ], 422);
        }

        $duplicateEmployeeMapping = EmployeeDeviceMapping::where('id', '!=', $mapping->id)
            ->where('employee_id', $emp->id)
            ->where('device_code', $deviceCode)
            ->first();

        if ($duplicateEmployeeMapping) {
            return response()->json([
                'status' => 'error',
                'message' => "{$emp->name} ({$emp->emp_code}) already has a mapping on device '{$deviceCode}'.",
            ], 422);
        }

        $mapping->update([
            'employee_id' => $emp->id,
            'device_code' => $deviceCode,
            'device_name' => array_key_exists('device_name', $validated)
                ? (trim((string) $validated['device_name']) ?: $deviceCode)
                : $mapping->device_name,
            'device_employee_id' => $deviceEmpId,
            'source_type' => $validated['source_type'] ?? $mapping->source_type,
            'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : $mapping->is_active,
            'notes' => array_key_exists('notes', $validated) ? $validated['notes'] : $mapping->notes,
            'updated_by' => $authUser->id,
        ]);

        $mapping->load(['employee.firm', 'creator', 'updater']);

        $this->auditService->log(
            'Device Mapping Updated',
            'User Management',
            "Updated ZKT mapping for {$emp->name} ({$emp->emp_code}) -> '{$deviceEmpId}' on '{$deviceCode}'.",
            $authUser,
            $before,
            $mapping->toArray(),
            $request->ip()
        );

        return response()->json([
            'status' => 'success',
            'success' => true,
            'message' => "Updated mapping for {$emp->name} ({$emp->emp_code}).",
            'data' => $mapping,
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $authUser = $request->user();
        if ($err = $this->authorizeMappingAccess($authUser)) {
            return $err;
        }

        $mapping = EmployeeDeviceMapping::with('employee')->findOrFail($id);
        $snapshot = $mapping->toArray();
        $empLabel = $mapping->employee ? "{$mapping->employee->name} ({$mapping->employee->emp_code})" : "#{$mapping->employee_id}";
        $deviceEmpId = $mapping->device_employee_id;

        $mapping->delete();

        $this->auditService->log(
            'Device Mapping Deleted',
            'User Management',
            "Removed ZKT Device ID '{$deviceEmpId}' mapping from {$empLabel}.",
            $authUser,
            $snapshot,
            null,
            $request->ip()
        );

        return response()->json([
            'status' => 'success',
            'success' => true,
            'message' => "Removed device mapping for {$empLabel}.",
        ]);
    }
}
