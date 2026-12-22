<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use App\Models\Policy;
use App\Models\Shift;
use App\Models\WeeklyOff;
use App\Services\AttendanceService;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AttendancePayrollSettingsController extends Controller
{
    protected AttendanceService $attendanceService;
    protected AuditService $auditService;

    public function __construct(AttendanceService $attendanceService, AuditService $auditService)
    {
        $this->attendanceService = $attendanceService;
        $this->auditService = $auditService;
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user || !$user->isAdmin()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action. Restricted to Administrators.'], 403);
        }

        $settings = [
            'office_start_time' => AppSetting::get('office_start_time', '10:00'),
            'office_closing_time' => AppSetting::get('office_closing_time', '19:30'),
            'late_grace_mins' => (int) AppSetting::get('late_grace_mins', 15),
            'early_grace_mins' => (int) AppSetting::get('early_grace_mins', 0),
            'overtime_grace_mins' => (int) AppSetting::get('overtime_grace_mins', 30),
            'salary_calculation_method' => AppSetting::get('salary_calculation_method', 'calendar_month_minutes'),
            'overtime_multiplier' => (float) AppSetting::get('overtime_multiplier', 1.0),
            'overtime_approval_required' => (bool) AppSetting::get('overtime_approval_required', false),
            'min_ot_mins' => (int) AppSetting::get('min_ot_mins', 0),
            'working_date' => AppSetting::get('working_date', now()->format('Y-m-d')),
            'effective_date' => AppSetting::get('attendance_policy_effective_date', '2026-11-01'),
        ];

        $shifts = Shift::all();
        $policies = Policy::with('shift')->get();
        $weeklyOffs = WeeklyOff::orderBy('day_of_week')->get();

        return response()->json([
            'status' => 'success',
            'settings' => $settings,
            'shifts' => $shifts,
            'policies' => $policies,
            'weekly_offs' => $weeklyOffs,
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user || !$user->isAdmin()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action. Restricted to Administrators.'], 403);
        }

        $request->validate([
            'office_start_time' => 'required|string',
            'office_closing_time' => 'required|string',
            'late_grace_mins' => 'required|integer|min:0',
            'early_grace_mins' => 'required|integer|min:0',
            'overtime_grace_mins' => 'required|integer|min:0',
            'salary_calculation_method' => 'required|string',
            'overtime_multiplier' => 'required|numeric|min:0.5',
            'overtime_approval_required' => 'nullable|boolean',
            'min_ot_mins' => 'nullable|integer|min:0',
            'working_date' => 'nullable|date',
            'effective_date' => 'nullable|date',
        ]);

        $before = [
            'office_start_time' => AppSetting::get('office_start_time'),
            'office_closing_time' => AppSetting::get('office_closing_time'),
            'late_grace_mins' => AppSetting::get('late_grace_mins'),
            'early_grace_mins' => AppSetting::get('early_grace_mins'),
            'overtime_grace_mins' => AppSetting::get('overtime_grace_mins'),
            'salary_calculation_method' => AppSetting::get('salary_calculation_method'),
            'overtime_multiplier' => AppSetting::get('overtime_multiplier'),
        ];

        AppSetting::set('office_start_time', $request->office_start_time);
        AppSetting::set('office_closing_time', $request->office_closing_time);
        AppSetting::set('late_grace_mins', (string) $request->late_grace_mins);
        AppSetting::set('early_grace_mins', (string) $request->early_grace_mins);
        AppSetting::set('overtime_grace_mins', (string) $request->overtime_grace_mins);
        AppSetting::set('salary_calculation_method', $request->salary_calculation_method);
        AppSetting::set('overtime_multiplier', (string) $request->overtime_multiplier);
        AppSetting::set('overtime_approval_required', $request->overtime_approval_required ? '1' : '0');
        AppSetting::set('min_ot_mins', (string) ($request->min_ot_mins ?? 0));
        if ($request->working_date) {
            AppSetting::set('working_date', $request->working_date);
        }
        if ($request->effective_date) {
            AppSetting::set('attendance_policy_effective_date', $request->effective_date);
        }

        // Also update standard General Shift start/end times & default policy graces
        $genShift = Shift::where('code', 'shift-gen')->first();
        if ($genShift) {
            $genShift->update([
                'start_time' => $request->office_start_time,
                'end_time' => $request->office_closing_time,
            ]);
        }
        $officePolicy = Policy::where('code', 'pol-office')->first();
        if ($officePolicy) {
            $officePolicy->update([
                'late_grace' => $request->late_grace_mins,
                'early_grace' => $request->early_grace_mins,
                'ot_grace' => $request->overtime_grace_mins,
            ]);
        }

        // Recalculate working date attendance with updated dynamic settings
        $curWorkingDate = AppSetting::get('working_date', now()->format('Y-m-d'));
        $this->attendanceService->syncAttendanceForDate($curWorkingDate);

        $this->auditService->log(
            'Attendance & Payroll Settings Updated',
            'Settings',
            "Updated attendance & payroll policies: Office {$request->office_start_time}–{$request->office_closing_time}, Late Grace {$request->late_grace_mins}m, OT Grace {$request->overtime_grace_mins}m, Method: {$request->salary_calculation_method}, OT Multiplier: {$request->overtime_multiplier}x",
            $user,
            $before,
            $request->all(),
            $request->ip()
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Attendance and payroll settings updated successfully. Policies applied dynamically.',
            'settings' => [
                'office_start_time' => $request->office_start_time,
                'office_closing_time' => $request->office_closing_time,
                'late_grace_mins' => (int) $request->late_grace_mins,
                'early_grace_mins' => (int) $request->early_grace_mins,
                'overtime_grace_mins' => (int) $request->overtime_grace_mins,
                'salary_calculation_method' => $request->salary_calculation_method,
                'overtime_multiplier' => (float) $request->overtime_multiplier,
                'overtime_approval_required' => (bool) $request->overtime_approval_required,
                'min_ot_mins' => (int) ($request->min_ot_mins ?? 0),
                'working_date' => $curWorkingDate,
                'effective_date' => $request->effective_date ?? '2026-11-01',
            ],
        ]);
    }
}
