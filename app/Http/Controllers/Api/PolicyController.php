<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\PayrollRecalculationLog;
use App\Models\Policy;
use App\Models\PolicyVersion;
use App\Models\Shift;
use App\Services\AttendanceService;
use App\Services\AuditService;
use App\Services\PolicyVersioningService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PolicyController extends Controller
{
    protected AttendanceService $attendanceService;
    protected AuditService $auditService;
    protected PolicyVersioningService $policyVersioningService;

    public function __construct(
        AttendanceService $attendanceService,
        AuditService $auditService,
        PolicyVersioningService $policyVersioningService
    ) {
        $this->attendanceService = $attendanceService;
        $this->auditService = $auditService;
        $this->policyVersioningService = $policyVersioningService;
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user && $user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action. Policy management is restricted to Super Admin.'], 403);
        }
        $shifts = Shift::withCount(['employees' => fn ($q) => $q->attendanceEligible()])->get();
        $relations = ['shift', 'employees'];
        if (Schema::hasTable('policy_versions')) {
            $relations[] = 'versions.changedByUser:id,name';
            $relations[] = 'versions.shift:id,name,start_time,end_time';
        }
        $policies = Policy::with($relations)->withCount('employees')->get();
        $employees = Employee::attendanceEligible()->with(['firm', 'policy', 'shift'])->orderBy('name')->get();

        $pendingAlerts = Schema::hasTable('payroll_recalculation_logs')
            ? PayrollRecalculationLog::with(['employee:id,emp_code,name,department,firm_id', 'policy:id,name'])
                ->where('status', 'pending')
                ->orderByDesc('id')
                ->get()
            : collect();

        return response()->json([
            'status' => 'success',
            'shifts' => $shifts,
            'policies' => $policies,
            'employees' => $employees,
            'recalculation_alerts' => $pendingAlerts,
            'can_backdate_policies' => (bool) $user?->isAdmin(),
        ]);
    }

    public function history(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        if ($user && $user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
        }

        $policy = Policy::with('shift')->findOrFail($id);
        $versions = Schema::hasTable('policy_versions')
            ? PolicyVersion::with(['shift:id,name,start_time,end_time', 'changedByUser:id,name'])
                ->where('policy_id', $policy->id)
                ->orderByDesc('version_number')
                ->get()
            : collect();

        return response()->json([
            'status' => 'success',
            'policy' => $policy,
            'versions' => $versions,
        ]);
    }

    // --- SHIFTS ---

    public function saveShift(Request $request, $id = null): JsonResponse
    {
        $user = $request->user();
        if ($user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
        }

        $request->validate([
            'name' => 'required|string',
            'start_time' => 'required|string',
            'end_time' => 'required|string',
        ]);

        if ($id) {
            $shift = Shift::findOrFail($id);
            $before = $shift->toArray();
            $shift->update([
                'name' => $request->name,
                'start_time' => $request->start_time,
                'end_time' => $request->end_time,
            ]);

            $this->auditService->log(
                'Shift Updated',
                'Policy',
                "Updated shift '{$shift->name}' ({$shift->start_time} - {$shift->end_time}).",
                $user,
                $before,
                $shift->toArray(),
                $request->ip()
            );

            return response()->json(['status' => 'success', 'message' => 'Shift updated successfully.', 'data' => $shift]);
        }

        $code = 'shift-' . strtolower(substr(preg_replace('/[^a-zA-Z0-9]/', '', $request->name), 0, 8)) . '-' . rand(10, 99);
        $shift = Shift::create([
            'code' => $code,
            'name' => $request->name,
            'start_time' => $request->start_time,
            'end_time' => $request->end_time,
        ]);

        $this->auditService->log(
            'Shift Created',
            'Policy',
            "Created shift '{$shift->name}' ({$shift->start_time} - {$shift->end_time}).",
            $user,
            null,
            $shift->toArray(),
            $request->ip()
        );

        return response()->json(['status' => 'success', 'message' => 'Shift created successfully.', 'data' => $shift], 201);
    }

    public function deleteShift(Request $request, $id): JsonResponse
    {
        $user = $request->user();
        if ($user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
        }

        $shift = Shift::withCount(['policies', 'employees'])->findOrFail($id);

        if ($shift->policies_count > 0 || $shift->employees_count > 0) {
            return response()->json([
                'status' => 'error',
                'message' => 'Cannot delete shift because it is assigned to policies or employees.',
            ], 422);
        }

        $name = $shift->name;
        $before = $shift->toArray();
        $shift->delete();

        $this->auditService->log(
            'Shift Deleted',
            'Policy',
            "Deleted shift '{$name}'.",
            $user,
            $before,
            null,
            $request->ip()
        );

        return response()->json(['status' => 'success', 'message' => 'Shift deleted successfully.']);
    }

    // --- POLICIES ---

    public function savePolicy(Request $request, $id = null): JsonResponse
    {
        $user = $request->user();
        if ($user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
        }

        $request->validate([
            'name' => 'required|string',
            'shift_id' => 'required|exists:shifts,id',
            'late_grace' => 'required|integer|min:0',
            'early_grace' => 'required|integer|min:0',
            'half_day_hours' => 'required|numeric|min:0',
            'full_day_hours' => 'required|numeric|min:0',
            'ot_grace' => 'required|integer|min:0',
            'min_ot_mins' => 'required|integer|min:0',
            'applicability' => 'nullable|in:all,selected',
            'effective_from' => 'nullable|date',
            'employee_ids' => 'nullable|array',
            'employee_ids.*' => 'integer|exists:employees,id',
            'change_note' => 'nullable|string|max:255',
        ]);

        if (($request->input('applicability') === 'selected') && empty($request->input('employee_ids'))) {
            return response()->json([
                'status' => 'error',
                'message' => 'Please select at least one employee when applicability is set to Selected Employees.',
            ], 422);
        }

        try {
            $res = $this->policyVersioningService->savePolicyWithVersion(
                $request->only([
                    'name', 'shift_id', 'late_grace', 'early_grace',
                    'half_day_hours', 'full_day_hours', 'ot_grace', 'min_ot_mins',
                    'applicability', 'effective_from', 'employee_ids', 'change_note',
                ]),
                $user,
                $id ? (int) $id : null,
                $request->ip()
            );

            $isUpdate = $id !== null;
            return response()->json([
                'status' => 'success',
                'message' => $isUpdate ? 'Policy updated successfully.' : 'Policy created successfully.',
                'data' => $res['policy'],
                'version' => $res['version'],
                'effective_from' => $res['effective_from'],
                'applicability' => $res['applicability'],
                'assigned_employee_ids' => $res['assigned_employee_ids'],
                'impact' => $res['impact'],
            ], $isUpdate ? 200 : 201);
        } catch (AuthorizationException $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 403);
        }
    }

    public function deletePolicy(Request $request, $id): JsonResponse
    {
        $user = $request->user();
        if ($user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
        }

        $policy = Policy::withCount('employees')->findOrFail($id);
        if ($policy->employees_count > 0) {
            return response()->json([
                'status' => 'error',
                'message' => 'Cannot delete policy because it is currently assigned to employees.',
            ], 422);
        }

        $name = $policy->name;
        $before = $policy->toArray();
        $policy->delete();

        $this->auditService->log(
            'Policy Deleted',
            'Policy',
            "Deleted policy '{$name}'.",
            $user,
            $before,
            null,
            $request->ip()
        );

        return response()->json(['status' => 'success', 'message' => 'Policy deleted successfully.']);
    }

    public function assignPolicy(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
        }

        $request->validate([
            'policy_id' => 'required|exists:policies,id',
            'applicability' => 'nullable|in:all,selected',
            'effective_from' => 'nullable|date',
            'employee_ids' => 'present|array',
            'employee_ids.*' => 'integer|exists:employees,id',
        ]);

        $policy = Policy::findOrFail($request->policy_id);
        $applicability = $request->input('applicability', 'selected');
        $effectiveFrom = $request->input('effective_from') ?: now()->format('Y-m-d');

        try {
            $res = $this->policyVersioningService->assignPolicyWithEffectiveDate(
                $policy,
                $applicability,
                $request->input('employee_ids', []),
                $effectiveFrom,
                $user,
                $request->ip()
            );

            return response()->json([
                'status' => 'success',
                'message' => "Policy '{$policy->name}' assigned to " . count($res['assigned_employee_ids']) . " employee(s) effective {$res['effective_from']}.",
                'version' => $res['version'],
                'effective_from' => $res['effective_from'],
                'assigned_employee_ids' => $res['assigned_employee_ids'],
                'impact' => $res['impact'],
            ]);
        } catch (AuthorizationException $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 403);
        }
    }

    public function assignShift(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
        }

        $request->validate([
            'shift_id' => 'nullable|exists:shifts,id',
            'employee_ids' => 'present|array',
            'employee_ids.*' => 'integer|exists:employees,id',
        ]);

        $shift = $request->shift_id ? Shift::findOrFail($request->shift_id) : null;
        $shiftId = $shift?->id;
        $selectedIds = array_values(array_unique(array_filter(array_map('intval', $request->input('employee_ids', [])))));

        $unassignedCount = 0;
        $assignedCount = count($selectedIds);

        DB::transaction(function () use ($shiftId, $selectedIds, &$unassignedCount) {
            if ($shiftId !== null) {
                $unassignQuery = Employee::where('shift_id', $shiftId);
                if (!empty($selectedIds)) {
                    $unassignQuery->whereNotIn('id', $selectedIds);
                }
                $unassignedCount = $unassignQuery->update(['shift_id' => null]);

                if (!empty($selectedIds)) {
                    Employee::whereIn('id', $selectedIds)->update(['shift_id' => $shiftId]);
                }
            } elseif (!empty($selectedIds)) {
                Employee::whereIn('id', $selectedIds)->update(['shift_id' => null]);
            }
        });

        $shiftName = $shift ? $shift->name : 'Policy default';

        $this->auditService->log(
            'Shift Assigned',
            'Policy',
            "Updated shift '{$shiftName}': {$assignedCount} assigned, {$unassignedCount} unassigned.",
            $user,
            null,
            ['shift_id' => $shiftId, 'employee_ids' => $selectedIds, 'assigned_count' => $assignedCount, 'unassigned_count' => $unassignedCount],
            $request->ip()
        );

        return response()->json([
            'status' => 'success',
            'message' => "Shift '{$shiftName}' updated ({$assignedCount} assigned" . ($unassignedCount > 0 ? ", {$unassignedCount} removed" : '') . ").",
            'assigned_count' => $assignedCount,
            'unassigned_count' => $unassignedCount,
        ]);
    }

    public function testDay(Request $request): JsonResponse
    {
        $request->validate([
            'punch_in' => 'nullable|string',
            'punch_out' => 'nullable|string',
            'policy_id' => 'required|exists:policies,id',
            'shift_id' => 'nullable|exists:shifts,id',
        ]);

        $policy = Policy::findOrFail($request->policy_id);
        $shift = $request->shift_id ? Shift::find($request->shift_id) : $policy->shift;

        $inTime = $request->punch_in;
        $outTime = $request->punch_out;

        if (!$inTime && !$outTime) {
            return response()->json([
                'status' => 'Absent',
                'worked_hours' => 0,
                'late_mins' => 0,
                'early_mins' => 0,
                'ot_mins' => 0,
            ]);
        }

        if (($inTime && !$outTime) || (!$inTime && $outTime)) {
            return response()->json([
                'status' => 'Missed punch',
                'worked_hours' => 0,
                'late_mins' => 0,
                'early_mins' => 0,
                'ot_mins' => 0,
            ]);
        }

        $inM = $this->attendanceService->timeToMins($inTime);
        $outM = $this->attendanceService->timeToMins($outTime);
        $workedMins = max(0, $outM - $inM);
        $workedHours = round($workedMins / 60, 2);

        $shiftStartM = $this->attendanceService->timeToMins($shift->start_time);
        $shiftEndM = $this->attendanceService->timeToMins($shift->end_time);

        $lateMins = max(0, $inM - ($shiftStartM + $policy->late_grace));
        $earlyMins = max(0, ($shiftEndM - $policy->early_grace) - $outM);
        $rawOt = max(0, $outM - ($shiftEndM + $policy->ot_grace));
        $otMins = $rawOt >= $policy->min_ot_mins ? $rawOt : 0;

        // Punched working days remain Present; deductions come strictly from late_mins / early_mins.
        $status = 'Present';

        return response()->json([
            'status' => $status,
            'worked_hours' => $workedHours,
            'worked_mins' => $workedMins,
            'late_mins' => $lateMins,
            'early_mins' => $earlyMins,
            'ot_mins' => $otMins,
            'shift' => "{$shift->start_time}–{$shift->end_time}",
        ]);
    }
}
