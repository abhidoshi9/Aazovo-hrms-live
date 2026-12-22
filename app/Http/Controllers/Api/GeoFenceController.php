<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use App\Models\Employee;
use App\Models\GeoFence;
use App\Services\AuditService;
use App\Services\GeoFenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GeoFenceController extends Controller
{
    protected GeoFenceService $geoFenceService;
    protected AuditService $auditService;

    public function __construct(GeoFenceService $geoFenceService, AuditService $auditService)
    {
        $this->geoFenceService = $geoFenceService;
        $this->auditService = $auditService;
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user && $user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
        }

        $fences = GeoFence::orderBy('created_at', 'asc')->get();
        $actionOutside = AppSetting::get('geo_action_outside', 'block');
        $employees = Employee::attendanceEligible()->with('firm')->get(['id', 'emp_code', 'name', 'designation', 'department', 'firm_id', 'geo_enabled', 'geo_status']);

        return response()->json([
            'status' => 'success',
            'fences' => $fences,
            'action_outside' => $actionOutside,
            'employees' => $employees,
        ]);
    }

    public function checkLive(Request $request): JsonResponse
    {
        $request->validate([
            'latitude' => 'required|numeric',
            'longitude' => 'required|numeric',
        ]);

        $check = $this->geoFenceService->evaluatePoint(
            (float) $request->latitude,
            (float) $request->longitude
        );

        return response()->json([
            'status' => 'success',
            'inside' => (bool) ($check['inside'] ?? false),
            'fence_name' => $check['fence']?->name ?? null,
            'allowed_radius' => $check['fence']?->radius ?? null,
            'distance_m' => $check['distance'] ?? null,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
        }

        $request->validate([
            'name' => 'required|string',
            'location' => 'required|string',
            'latitude' => 'required|numeric',
            'longitude' => 'required|numeric',
            'radius' => 'required|integer|min:10',
        ]);

        $code = 'GEO-' . (GeoFence::count() + 1);
        $fence = GeoFence::create([
            'code' => $code,
            'name' => $request->name,
            'location' => $request->location,
            'latitude' => (float) $request->latitude,
            'longitude' => (float) $request->longitude,
            'radius' => (int) $request->radius,
            'is_active' => true,
        ]);

        // Enforce strict geo-fence punch restriction whenever an office location is configured
        AppSetting::set('geo_action_outside', 'block');

        $this->auditService->log(
            'Geo-Fence Created',
            'Geo-Fence',
            "Added geo-fence '{$fence->name}' at {$fence->location} (Radius: {$fence->radius}m).",
            $user,
            null,
            $fence->toArray(),
            $request->ip()
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Geo-fence created successfully.',
            'data' => $fence,
        ], 201);
    }

    public function update(Request $request, $id): JsonResponse
    {
        $user = $request->user();
        if ($user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
        }

        $fence = GeoFence::findOrFail($id);
        $before = $fence->toArray();

        $request->validate([
            'name' => 'required|string',
            'location' => 'required|string',
            'latitude' => 'required|numeric',
            'longitude' => 'required|numeric',
            'radius' => 'required|integer|min:10',
        ]);

        $fence->update([
            'name' => $request->name,
            'location' => $request->location,
            'latitude' => (float) $request->latitude,
            'longitude' => (float) $request->longitude,
            'radius' => (int) $request->radius,
        ]);

        AppSetting::set('geo_action_outside', 'block');

        $this->auditService->log(
            'Geo-Fence Updated',
            'Geo-Fence',
            "Updated geo-fence '{$fence->name}'.",
            $user,
            $before,
            $fence->toArray(),
            $request->ip()
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Geo-fence updated successfully.',
            'data' => $fence,
        ]);
    }

    public function destroy(Request $request, $id): JsonResponse
    {
        $user = $request->user();
        if ($user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
        }

        $fence = GeoFence::findOrFail($id);
        $name = $fence->name;
        $before = $fence->toArray();
        $fence->delete();

        $this->auditService->log(
            'Geo-Fence Deleted',
            'Geo-Fence',
            "Deleted geo-fence '{$name}'.",
            $user,
            $before,
            null,
            $request->ip()
        );

        return response()->json(['status' => 'success', 'message' => 'Geo-fence deleted successfully.']);
    }

    public function updateSetting(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
        }

        $request->validate([
            'action_outside' => 'required|in:flag,block',
        ]);

        AppSetting::set('geo_action_outside', $request->action_outside);

        $actionLabel = $request->action_outside === 'block' ? 'Block outside punches' : 'Accept & flag outside punches';

        $this->auditService->log(
            'Geo-Fence Policy Changed',
            'Geo-Fence',
            "Outside-fence action updated to: {$actionLabel}.",
            $user,
            null,
            ['geo_action_outside' => $request->action_outside],
            $request->ip()
        );

        return response()->json([
            'status' => 'success',
            'message' => "Geo-fence policy updated to: {$actionLabel}.",
            'action_outside' => $request->action_outside,
        ]);
    }

    public function toggleEmployeeGeo(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
        }

        $request->validate([
            'employee_id' => 'required|exists:employees,id',
        ]);

        $emp = Employee::findOrFail($request->employee_id);
        $emp->geo_enabled = !$emp->geo_enabled;
        if (!$emp->geo_enabled) {
            $emp->geo_status = 'Fence off';
        } else {
            $emp->geo_status = 'Inside fence';
        }
        $emp->save();

        $statusText = $emp->geo_enabled ? 'enabled' : 'disabled (bypass)';

        $this->auditService->log(
            'Employee Geo-fence Toggled',
            'Geo-Fence',
            "Geo-fence {$statusText} for {$emp->name}.",
            $user,
            null,
            ['employee_id' => $emp->id, 'geo_enabled' => $emp->geo_enabled],
            $request->ip()
        );

        return response()->json([
            'status' => 'success',
            'message' => "Geo-fence {$statusText} for {$emp->name}.",
            'employee' => $emp,
        ]);
    }
}
