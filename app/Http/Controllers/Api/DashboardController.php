<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use App\Models\AttendancePunch;
use App\Models\AttendanceRecord;
use App\Models\AttendanceRegularization;
use App\Models\Employee;
use App\Models\GeoFence;
use App\Models\LeaveRequest;
use App\Services\AttendanceService;
use App\Services\PayrollService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    protected AttendanceService $attendanceService;
    protected PayrollService $payrollService;

    public function __construct(AttendanceService $attendanceService, PayrollService $payrollService)
    {
        $this->attendanceService = $attendanceService;
        $this->payrollService = $payrollService;
    }

    public function stats(Request $request): JsonResponse
    {
        $user = $request->user();
        $dateStr = $request->query('date') ?: now()->format('Y-m-d');
        $firmFilter = $request->query('firm', 'all');
        $defaultMonth = Carbon::parse($dateStr)->format('Y-m');
        $requestedLeaveMonth = $request->query('leave_month', $defaultMonth);
        if (!preg_match('/^\d{4}-\d{2}$/', (string) $requestedLeaveMonth)) {
            $requestedLeaveMonth = $defaultMonth;
        }

        // Ensure records exist for this date
        $this->attendanceService->syncAttendanceForDate($dateStr);

        // ==========================================
        // RBAC: STRICT EMPLOYEE VIEW
        // ==========================================
        if ($user && $user->isEmployee()) {
            $myEmp = $user->employee;
            if (!$myEmp) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'No employee profile linked to user account.',
                ], 403);
            }

            // Employee punches for today
            $myPunches = AttendancePunch::where('employee_id', $myEmp->id)
                ->whereDate('punch_time', $dateStr)
                ->orderBy('id', 'asc')
                ->get();

            $lastPunch = $myPunches->last();
            $lastPunchType = $lastPunch ? $lastPunch->type : null;
            $canPunchIn = ($lastPunchType !== 'in');
            $canPunchOut = ($lastPunchType === 'in');

            // Today's single attendance record
            $myTodayRecord = AttendanceRecord::where('employee_id', $myEmp->id)
                ->where('date', $dateStr)
                ->with(['employee.shift', 'employee.policy'])
                ->first();

            // Monthly stats & calculations
            $monthStr = Carbon::parse($dateStr)->format('Y-m');
            $myAttendance = $this->attendanceService->calculateMonthlyAttendance($myEmp, $monthStr);
            $salarySummary = $this->payrollService->getEmployeeSalarySummary($myEmp->id, $monthStr);

            $approvedLateCount = AttendanceRegularization::where('employee_id', $myEmp->id)
                ->where('date', 'like', "{$monthStr}%")
                ->where('type', 'late_arrival')
                ->where('status', 'Approved')
                ->count();

            $approvedEarlyCount = AttendanceRegularization::where('employee_id', $myEmp->id)
                ->where('date', 'like', "{$monthStr}%")
                ->where('type', 'early_departure')
                ->where('status', 'Approved')
                ->count();

            $recentLeaves = LeaveRequest::where('employee_id', $myEmp->id)
                ->latest()
                ->take(5)
                ->get();

            $recentRegularizations = AttendanceRegularization::where('employee_id', $myEmp->id)
                ->latest()
                ->take(5)
                ->get();

            return response()->json([
                'status' => 'success',
                'role' => 'employee',
                'date' => $dateStr,
                'my_record' => $myTodayRecord,
                'my_punches' => $myPunches,
                'previous_missed_checkout' => $this->attendanceService->getPreviousMissedCheckout($myEmp->id, $dateStr),
                'can_punch_in' => $canPunchIn,
                'can_punch_out' => $canPunchOut,
                'last_punch_type' => $lastPunchType,
                'geo_enabled' => (bool) $myEmp->geo_enabled,
                'has_active_fences' => GeoFence::where('is_active', true)->exists(),
                'geo_action_outside' => AppSetting::get('geo_action_outside', 'block'),
                'stats' => [
                    'present_days' => $myAttendance['days_worked'],
                    'absent_days' => $myAttendance['absent_days'],
                    'half_days' => $myAttendance['half_days'],
                    'on_leave_days' => $myAttendance['lwp_days'],
                    'late_mins' => $myAttendance['late_mins'],
                    'early_mins' => $myAttendance['early_mins'],
                    'ot_mins' => $myAttendance['ot_mins'],
                    'ot_hours' => round($myAttendance['ot_mins'] / 60, 2),
                    'approved_late_arrivals' => $approvedLateCount,
                    'approved_early_departures' => $approvedEarlyCount,
                    'working_days' => $myAttendance['working_days'],
                    'total_days' => $myAttendance['total_days'],
                ],
                'salary_summary' => [
                    'monthly_salary' => (float) $myEmp->salary,
                    'calendar_days' => $salarySummary['calendar_days'],
                    'total_monthly_minutes' => $salarySummary['total_monthly_minutes'],
                    'per_minute_salary' => $salarySummary['per_minute_salary'],
                    'ot_multiplier' => $salarySummary['ot_multiplier'],
                    'late_deduction' => $salarySummary['late_deduction'],
                    'early_deduction' => $salarySummary['early_deduction'],
                    'ot_pay' => $salarySummary['ot_pay'],
                    'gross_earnings' => $salarySummary['gross_earnings'],
                    'total_deductions' => $salarySummary['total_deductions'],
                    'net_payable' => $salarySummary['net_payable'],
                ],
                'recent_leaves' => $recentLeaves,
                'recent_regularizations' => $recentRegularizations,
                'attendance_breakdown' => $myTodayRecord ? [$myTodayRecord] : [],
            ]);
        }

        // ==========================================
        // ADMIN / HR VIEW (Company-Wide, excluding Super Admin from attendance)
        // ==========================================
        $empQuery = Employee::attendanceEligible();
        if ($firmFilter && $firmFilter !== 'all') {
            $empQuery->whereHas('firm', fn($q) => $q->where('name', $firmFilter));
        }
        $totalEmployees = $empQuery->count();
        $empIds = $empQuery->pluck('id');

        // Attendance counts for this date
        $records = AttendanceRecord::whereIn('employee_id', $empIds)
            ->where('date', $dateStr)
            ->with(['employee.firm', 'employee.shift', 'employee.policy'])
            ->get();

        $presentCount = $records->where('is_present', true)->count();
        $absentCount = $records->where('is_absent', true)->count();
        $halfDayCount = $records->where('is_half_day', true)->count();
        $onLeaveCount = $records->where('is_on_leave', true)->count();
        $mspCount = $records->where('is_msp', true)->count();
        $holidayCount = $records->where('is_holiday', true)->count();
        $weeklyOffCount = $records->where('is_weekly_off', true)->count();

        // Approvals Summary
        $pendingLeaves = LeaveRequest::where('status', 'Pending')
            ->whereIn('employee_id', $empIds)
            ->count();

        $pendingAr = AttendanceRegularization::where('status', 'Pending')
            ->whereIn('employee_id', $empIds)
            ->count();

        $myTodayRecord = null;
        $myPunches = [];
        $lastPunchType = null;
        $isSuperAdmin = $user && $user->isSuperAdmin();
        $canPunchIn = !$isSuperAdmin;
        $canPunchOut = false;

        $myEmp = $user?->employee;
        $previousMissedCheckout = null;
        if ($myEmp && !$isSuperAdmin) {
            $myTodayRecord = $records->where('employee_id', $myEmp->id)->first();
            $myPunches = AttendancePunch::where('employee_id', $myEmp->id)
                ->whereDate('punch_time', $dateStr)
                ->orderBy('id', 'asc')
                ->get();

            $lastPunch = $myPunches->last();
            $lastPunchType = $lastPunch ? $lastPunch->type : null;
            $canPunchIn = ($lastPunchType !== 'in');
            $canPunchOut = ($lastPunchType === 'in');
            $previousMissedCheckout = $this->attendanceService->getPreviousMissedCheckout($myEmp->id, $dateStr);
        }

        // Attach today's tracked punches to every record in attendance_breakdown
        $punchesGrouped = AttendancePunch::whereDate('punch_time', $dateStr)
            ->orderBy('id', 'asc')
            ->get()
            ->groupBy('employee_id');

        $records->each(function ($r) use ($punchesGrouped) {
            $r->today_punches = $punchesGrouped->get($r->employee_id, collect());
            $r->punches_count = $r->today_punches->count();
        });

        // On Leave Today (Approved leave requests covering $dateStr, plus any AttendanceRecord marked is_on_leave)
        $onLeaveToday = LeaveRequest::whereIn('employee_id', $empIds)
            ->where('status', 'Approved')
            ->whereDate('from_date', '<=', $dateStr)
            ->whereDate('to_date', '>=', $dateStr)
            ->with(['employee.firm'])
            ->orderBy('from_date', 'asc')
            ->get()
            ->map(function ($lv) {
                return [
                    'id' => $lv->id,
                    'code' => $lv->code,
                    'employee_id' => $lv->employee_id,
                    'employee' => $lv->employee,
                    'from_date' => $lv->from_date?->format('Y-m-d'),
                    'to_date' => $lv->to_date?->format('Y-m-d'),
                    'half_day' => (bool) $lv->half_day,
                    'half_day_type' => $lv->half_day_type,
                    'reason' => $lv->reason,
                    'status' => $lv->status,
                ];
            })
            ->values();

        $todayLeaveEmpIds = $onLeaveToday->pluck('employee_id')->all();
        $records->where('is_on_leave', true)->each(function ($rec) use (&$onLeaveToday, $todayLeaveEmpIds, $dateStr) {
            if (!in_array($rec->employee_id, $todayLeaveEmpIds, true) && $rec->employee) {
                $onLeaveToday->push([
                    'id' => 'att-' . $rec->id,
                    'code' => null,
                    'employee_id' => $rec->employee_id,
                    'employee' => $rec->employee,
                    'from_date' => $dateStr,
                    'to_date' => $dateStr,
                    'half_day' => false,
                    'half_day_type' => null,
                    'reason' => 'Approved Leave',
                    'status' => 'Approved',
                ]);
            }
        });

        // Upcoming Future Leaves for the selected month (strictly excluding past dates)
        $tomorrowStr = Carbon::parse($dateStr)->addDay()->format('Y-m-d');
        $monthCarbon = Carbon::createFromFormat('Y-m', $requestedLeaveMonth);
        $monthStartStr = $monthCarbon->copy()->startOfMonth()->format('Y-m-d');
        $monthEndStr = $monthCarbon->copy()->endOfMonth()->format('Y-m-d');

        $upcomingLeavesMonth = collect();
        if ($monthEndStr >= $tomorrowStr) {
            $effectiveStartStr = $monthStartStr > $tomorrowStr ? $monthStartStr : $tomorrowStr;
            $upcomingQuery = LeaveRequest::whereIn('employee_id', $empIds)
                ->where('status', 'Approved')
                ->whereDate('to_date', '>=', $effectiveStartStr)
                ->whereDate('from_date', '<=', $monthEndStr)
                ->with(['employee.firm'])
                ->orderBy('from_date', 'asc');

            // In the active month, avoid duplicating leaves already active today in On Leave Today
            if ($requestedLeaveMonth === $defaultMonth) {
                $upcomingQuery->whereDate('from_date', '>=', $tomorrowStr);
            }

            $upcomingLeavesMonth = $upcomingQuery->get()->map(function ($lv) {
                return [
                    'id' => $lv->id,
                    'code' => $lv->code,
                    'employee_id' => $lv->employee_id,
                    'employee' => $lv->employee,
                    'from_date' => $lv->from_date?->format('Y-m-d'),
                    'to_date' => $lv->to_date?->format('Y-m-d'),
                    'half_day' => (bool) $lv->half_day,
                    'half_day_type' => $lv->half_day_type,
                    'reason' => $lv->reason,
                    'status' => $lv->status,
                ];
            })->values();
        }

        return response()->json([
            'status' => 'success',
            'role' => $user ? $user->role : 'admin',
            'date' => $dateStr,
            'firm' => $firmFilter,
            'leave_month' => $requestedLeaveMonth,
            'stats' => [
                'total_employees' => $totalEmployees,
                'present' => $presentCount,
                'absent' => $absentCount,
                'half_day' => $halfDayCount,
                'on_leave' => $onLeaveCount,
                'missed_punch' => $mspCount,
                'holiday' => $holidayCount,
                'weekly_off' => $weeklyOffCount,
                'pending_leaves' => $pendingLeaves,
                'pending_ar' => $pendingAr,
                'total_pending_approvals' => $pendingLeaves + $pendingAr,
            ],
            'attendance_breakdown' => $records,
            'on_leave_today' => $onLeaveToday,
            'upcoming_leaves_month' => $upcomingLeavesMonth,
            'my_record' => $myTodayRecord,
            'my_punches' => $myPunches,
            'previous_missed_checkout' => $previousMissedCheckout,
            'can_punch_in' => $canPunchIn,
            'can_punch_out' => $canPunchOut,
            'last_punch_type' => $lastPunchType,
            'exempt_from_punch' => $isSuperAdmin,
            'geo_enabled' => $myEmp ? (bool) $myEmp->geo_enabled : true,
            'has_active_fences' => GeoFence::where('is_active', true)->exists(),
            'geo_action_outside' => AppSetting::get('geo_action_outside', 'block'),
        ]);
    }
}
