<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\WeeklyOff;
use App\Services\AttendanceService;
use App\Services\PayrollService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    protected AttendanceService $attendanceService;
    protected PayrollService $payrollService;

    public function __construct(AttendanceService $attendanceService, PayrollService $payrollService)
    {
        $this->attendanceService = $attendanceService;
        $this->payrollService = $payrollService;
    }

    public function generate(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user && $user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action. Employees cannot access company-wide reports.'], 403);
        }

        $type = $request->query('type', 'daily_attendance');
        $dateStr = $request->query('date') ?: now()->format('Y-m-d');
        $monthStr = $request->query('month') ?: now()->format('Y-m');
        $fromDateInput = $request->query('from_date');
        $toDateInput = $request->query('to_date');
        $firm = $request->query('firm', 'all');
        $department = $request->query('department', 'all');
        $empStatus = $request->query('emp_status', 'active'); // active | inactive | all
        $rawEmpIds = $request->query('employee_ids');
        $selectedEmpIds = [];
        if (is_array($rawEmpIds)) {
            $selectedEmpIds = array_values(array_filter(array_map('intval', $rawEmpIds)));
        } elseif (is_string($rawEmpIds) && trim($rawEmpIds) !== '') {
            $selectedEmpIds = array_values(array_filter(array_map('intval', explode(',', $rawEmpIds))));
        }

        $hasDateRange = !empty($fromDateInput) && !empty($toDateInput);
        if ($hasDateRange) {
            try {
                $startDate = Carbon::parse($fromDateInput)->startOfDay();
                $endDate = Carbon::parse($toDateInput)->startOfDay();
            } catch (\Throwable $e) {
                return response()->json(['status' => 'error', 'message' => 'Invalid from_date or to_date parameter.'], 422);
            }
            if ($endDate->lt($startDate)) {
                return response()->json(['status' => 'error', 'message' => 'To date must be on or after From date.'], 422);
            }
            if ($startDate->diffInDays($endDate) > 92) {
                return response()->json(['status' => 'error', 'message' => 'Date range cannot exceed 93 days.'], 422);
            }
            $periodMonth = $startDate->format('Y-m');
        } else {
            try {
                $startDate = Carbon::createFromFormat('Y-m', $monthStr)->startOfMonth();
            } catch (\Throwable $e) {
                $monthStr = now()->format('Y-m');
                $startDate = Carbon::createFromFormat('Y-m', $monthStr)->startOfMonth();
            }
            $endDate = $startDate->copy()->endOfMonth()->startOfDay();
            $periodMonth = $monthStr;
        }

        $startStr = $startDate->format('Y-m-d');
        $endStr = $endDate->format('Y-m-d');

        $empQuery = Employee::with(['firm', 'policy', 'shift', 'user:id,is_active,role'])
            ->where(function ($q) {
                $q->whereDoesntHave('user')
                    ->orWhereHas('user', fn ($uq) => $uq->where('role', '!=', 'super_admin'));
            });

        if ($empStatus === 'inactive') {
            $empQuery->whereHas('user', fn ($uq) => $uq->where('is_active', false));
        } elseif ($empStatus !== 'all') {
            $empQuery->attendanceEligible();
        }

        if ($firm && $firm !== 'all') {
            $empQuery->whereHas('firm', fn ($q) => $q->where('name', $firm));
        }

        $departments = (clone $empQuery)
            ->whereNotNull('department')
            ->where('department', '!=', '')
            ->distinct()
            ->orderBy('department')
            ->pluck('department')
            ->values();

        if ($department && $department !== 'all') {
            $empQuery->where('department', $department);
        }

        $employeesList = (clone $empQuery)
            ->orderBy('name')
            ->get(['id', 'emp_code', 'name', 'department']);

        if (!empty($selectedEmpIds)) {
            $empQuery->whereIn('id', $selectedEmpIds);
        }

        $employees = $empQuery->orderBy('name')->get();
        $empIds = $employees->pluck('id');

        switch ($type) {
            case 'daily_attendance':
                if ($hasDateRange) {
                    $this->attendanceService->reconcilePastMissedPunches();
                    $todayStr = Carbon::today()->format('Y-m-d');
                    if ($todayStr >= $startStr && $todayStr <= $endStr) {
                        $this->attendanceService->syncAttendanceForDate($todayStr);
                    }
                    $records = AttendanceRecord::with(['employee.firm', 'employee.shift'])
                        ->whereIn('employee_id', $empIds)
                        ->whereBetween('date', [$startStr, $endStr])
                        ->orderBy('date', 'asc')
                        ->orderBy('employee_id', 'asc')
                        ->get();

                    return response()->json([
                        'status' => 'success',
                        'type' => $type,
                        'from_date' => $startStr,
                        'to_date' => $endStr,
                        'departments' => $departments,
                        'employees_list' => $employeesList,
                        'data' => $records,
                    ]);
                }

                $this->attendanceService->syncAttendanceForDate($dateStr);
                $records = AttendanceRecord::with(['employee.firm', 'employee.shift'])
                    ->whereIn('employee_id', $empIds)
                    ->where('date', $dateStr)
                    ->get();

                return response()->json([
                    'status' => 'success',
                    'type' => $type,
                    'date' => $dateStr,
                    'departments' => $departments,
                    'employees_list' => $employeesList,
                    'data' => $records,
                ]);

            case 'daily_roster':
                $this->attendanceService->syncAttendanceForDate($dateStr);
                $records = AttendanceRecord::with(['employee.firm', 'employee.shift', 'employee.policy'])
                    ->whereIn('employee_id', $empIds)
                    ->where('date', $dateStr)
                    ->get();

                return response()->json([
                    'status' => 'success',
                    'type' => $type,
                    'date' => $dateStr,
                    'departments' => $departments,
                    'employees_list' => $employeesList,
                    'data' => $records,
                ]);

            case 'monthly_roster':
                ['dates' => $datesMeta, 'rows' => $rosterData] = $this->buildRangeMatrix(
                    $employees,
                    $empIds,
                    $startDate,
                    $endDate
                );

                return response()->json([
                    'status' => 'success',
                    'type' => $type,
                    'month' => $hasDateRange ? null : $periodMonth,
                    'from_date' => $startStr,
                    'to_date' => $endStr,
                    'days_in_month' => count($datesMeta),
                    'dates' => $datesMeta,
                    'departments' => $departments,
                    'employees_list' => $employeesList,
                    'data' => $rosterData,
                ]);

            case 'monthly_summary':
                if ($hasDateRange) {
                    ['rows' => $matrixRows] = $this->buildRangeMatrix(
                        $employees,
                        $empIds,
                        $startDate,
                        $endDate
                    );
                    $summaryData = array_map(fn (array $r) => [
                        'employee' => $r['employee'],
                        'attendance' => $r['summary'],
                    ], $matrixRows);

                    return response()->json([
                        'status' => 'success',
                        'type' => $type,
                        'from_date' => $startStr,
                        'to_date' => $endStr,
                        'departments' => $departments,
                        'employees_list' => $employeesList,
                        'data' => $summaryData,
                    ]);
                }

                $this->attendanceService->reconcilePastMissedPunches();
                $summaryData = [];
                foreach ($employees as $emp) {
                    $att = $this->attendanceService->calculateMonthlyAttendance($emp, $periodMonth);
                    $summaryData[] = [
                        'employee' => $emp,
                        'attendance' => $att,
                    ];
                }

                return response()->json([
                    'status' => 'success',
                    'type' => $type,
                    'month' => $periodMonth,
                    'from_date' => $startStr,
                    'to_date' => $endStr,
                    'departments' => $departments,
                    'employees_list' => $employeesList,
                    'data' => $summaryData,
                ]);

            case 'leave_report':
                $leaves = LeaveRequest::with(['employee.firm', 'reviewer'])
                    ->whereIn('employee_id', $empIds)
                    ->whereDate('from_date', '<=', $endStr)
                    ->whereDate('to_date', '>=', $startStr)
                    ->orderBy('from_date', 'asc')
                    ->get();

                return response()->json([
                    'status' => 'success',
                    'type' => $type,
                    'month' => $hasDateRange ? null : $periodMonth,
                    'from_date' => $startStr,
                    'to_date' => $endStr,
                    'departments' => $departments,
                    'employees_list' => $employeesList,
                    'data' => $leaves,
                ]);

            case 'overtime_report':
                $records = AttendanceRecord::with(['employee.firm', 'employee.shift', 'employee.policy'])
                    ->whereIn('employee_id', $empIds)
                    ->whereBetween('date', [$startStr, $endStr])
                    ->where('ot_mins', '>', 0)
                    ->orderBy('date', 'asc')
                    ->orderBy('employee_id', 'asc')
                    ->get();

                return response()->json([
                    'status' => 'success',
                    'type' => $type,
                    'month' => $hasDateRange ? null : $periodMonth,
                    'from_date' => $startStr,
                    'to_date' => $endStr,
                    'departments' => $departments,
                    'employees_list' => $employeesList,
                    'data' => $records,
                ]);

            case 'salary_slips':
                $salaryRows = $this->payrollService->calculateSalaryMaster(
                    $periodMonth,
                    $firm,
                    !empty($selectedEmpIds) ? $selectedEmpIds : null
                );
                if ($user->isEmployee()) {
                    $salaryRows = array_filter($salaryRows, fn ($r) => $r['employee']->id === $user->employee?->id);
                }

                return response()->json([
                    'status' => 'success',
                    'type' => $type,
                    'month' => $periodMonth,
                    'from_date' => $startStr,
                    'to_date' => $endStr,
                    'departments' => $departments,
                    'employees_list' => $employeesList,
                    'data' => array_values($salaryRows),
                ]);

            default:
                return response()->json(['status' => 'error', 'message' => 'Unknown report type.'], 400);
        }
    }

    /**
     * Build a preloaded day-by-day matrix and per-employee summary across an arbitrary date range.
     *
     * @return array{dates: array<int, array<string, mixed>>, rows: array<int, array<string, mixed>>}
     */
    protected function buildRangeMatrix($employees, $empIds, Carbon $startDate, Carbon $endDate): array
    {
        $this->attendanceService->reconcilePastMissedPunches();

        $startStr = $startDate->format('Y-m-d');
        $endStr = $endDate->format('Y-m-d');
        $todayStr = Carbon::today()->format('Y-m-d');

        // Ensure today's attendance records are fresh if today falls inside the requested window
        if ($todayStr >= $startStr && $todayStr <= $endStr) {
            $this->attendanceService->syncAttendanceForDate($todayStr);
        }

        $datesMeta = [];
        for ($cursor = $startDate->copy(); $cursor->lte($endDate); $cursor->addDay()) {
            $datesMeta[] = [
                'date' => $cursor->format('Y-m-d'),
                'day' => (int) $cursor->format('j'),
                'month' => (int) $cursor->format('n'),
                'month_short' => $cursor->format('M'),
                'weekday' => $cursor->format('D'),
                'day_of_week' => $cursor->dayOfWeek,
                'label' => $cursor->format('j D'),
            ];
        }

        $recordsByKey = AttendanceRecord::whereIn('employee_id', $empIds)
            ->whereBetween('date', [$startStr, $endStr])
            ->get()
            ->keyBy(fn ($r) => $r->employee_id . '_' . ($r->date instanceof Carbon ? $r->date->format('Y-m-d') : (string) $r->date));

        $holidaysByDate = Holiday::whereBetween('date', [$startStr, $endStr])
            ->get()
            ->groupBy(fn ($h) => $h->date instanceof Carbon ? $h->date->format('Y-m-d') : (string) $h->date);

        $weeklyOffDays = WeeklyOff::where('is_active', true)
            ->pluck('day_of_week')
            ->map(fn ($d) => (int) $d)
            ->all();

        $approvedLeavesByEmp = LeaveRequest::whereIn('employee_id', $empIds)
            ->where('status', 'Approved')
            ->whereDate('from_date', '<=', $endStr)
            ->whereDate('to_date', '>=', $startStr)
            ->get()
            ->groupBy('employee_id');

        $rosterData = [];

        foreach ($employees as $emp) {
            $firmName = $emp->firm?->name ?? '';
            $joiningStr = $emp->joining_date ? $emp->joining_date->format('Y-m-d') : null;
            $empLeaves = $approvedLeavesByEmp->get($emp->id, collect());

            $dayStatuses = [];
            $entries = [];

            $presentDays = 0;
            $absentDays = 0;
            $halfDays = 0;
            $missedPunchDays = 0;
            $holidayDays = 0;
            $weeklyOffDaysCount = 0;
            $leaveDays = 0.0;
            $naDays = 0;
            $workedHours = 0.0;
            $lateMins = 0;
            $earlyMins = 0;
            $otMins = 0;

            foreach ($datesMeta as $idx => $meta) {
                $curDate = $meta['date'];
                $rec = $recordsByKey->get($emp->id . '_' . $curDate);

                // Pre-joining date
                if ($joiningStr && $curDate < $joiningStr) {
                    $cell = $this->matrixCell($curDate, 'NA', 'Not Applicable (Pre-Joining)', 'pill-off', $rec);
                    $naDays++;
                    $dayStatuses[$idx + 1] = $cell;
                    $entries[] = $cell;
                    continue;
                }

                // 1. Holiday
                $dayHolidays = $holidaysByDate->get($curDate, collect());
                $matchedHoliday = $dayHolidays->first(fn ($h) => $h->applies_to === 'all' || $h->applies_to === $firmName);
                if ($matchedHoliday) {
                    $cell = $this->matrixCell($curDate, 'H', 'Holiday (' . $matchedHoliday->name . ')', 'pill-holiday', $rec);
                    $holidayDays++;
                    $dayStatuses[$idx + 1] = $cell;
                    $entries[] = $cell;
                    continue;
                }

                // 2. Weekly Off
                if (in_array($meta['day_of_week'], $weeklyOffDays, true)) {
                    $cell = $this->matrixCell($curDate, 'WO', 'Weekly Off', 'pill-off', $rec);
                    $weeklyOffDaysCount++;
                    $dayStatuses[$idx + 1] = $cell;
                    $entries[] = $cell;
                    continue;
                }

                // 3. Approved Leave
                $matchedLeave = $empLeaves->first(function ($lv) use ($curDate) {
                    $from = $lv->from_date instanceof Carbon ? $lv->from_date->format('Y-m-d') : (string) $lv->from_date;
                    $to = $lv->to_date instanceof Carbon ? $lv->to_date->format('Y-m-d') : (string) $lv->to_date;

                    return $curDate >= $from && $curDate <= $to;
                });
                if ($matchedLeave) {
                    if ($matchedLeave->half_day) {
                        $cell = $this->matrixCell($curDate, 'HD', 'Half Day Leave', 'pill-halfday', $rec);
                        $halfDays++;
                        $leaveDays += 0.5;
                    } else {
                        $cell = $this->matrixCell($curDate, 'L', 'On Leave', 'pill-leave', $rec);
                        $leaveDays += 1.0;
                    }
                    $dayStatuses[$idx + 1] = $cell;
                    $entries[] = $cell;
                    continue;
                }

                // 4. Future dates without scheduled Holiday/WO/Leave
                if ($curDate > $todayStr) {
                    $cell = $this->matrixCell($curDate, 'NA', 'Upcoming / Not Applicable', 'pill-off', $rec);
                    $naDays++;
                    $dayStatuses[$idx + 1] = $cell;
                    $entries[] = $cell;
                    continue;
                }

                // 5. Recorded attendance on past/current working days
                if ($rec) {
                    $workedHours += (float) ($rec->worked_hours ?? 0);
                    $lateMins += (int) ($rec->late_mins ?? 0);
                    $earlyMins += (int) ($rec->early_mins ?? 0);
                    $otMins += (int) ($rec->ot_mins ?? 0);

                    if ($rec->is_msp || $rec->status === 'Missed punch') {
                        $statusText = ($rec->punch_in && !$rec->punch_out) ? 'Punch Out Missed' : 'Missed punch';
                        $cell = $this->matrixCell($curDate, 'M', $statusText, 'pill-msp', $rec);
                        $missedPunchDays++;
                    } elseif (
                        $rec->is_present
                        || ($rec->punch_in && $rec->punch_out && !$rec->is_on_leave)
                    ) {
                        $cell = $this->matrixCell($curDate, 'P', 'Present', 'pill-present', $rec);
                        $presentDays++;
                    } elseif ($rec->is_half_day) {
                        $cell = $this->matrixCell($curDate, 'HD', 'Half Day', 'pill-halfday', $rec);
                        $halfDays++;
                    } else {
                        $cell = $this->matrixCell($curDate, 'A', 'Absent', 'pill-absent', $rec);
                        $absentDays++;
                    }
                } else {
                    $cell = $this->matrixCell($curDate, 'A', 'Absent', 'pill-absent', null);
                    $absentDays++;
                }

                $dayStatuses[$idx + 1] = $cell;
                $entries[] = $cell;
            }

            $totalDays = count($datesMeta);
            $workingDays = max(0, $totalDays - $holidayDays - $weeklyOffDaysCount - $naDays);
            $daysWorked = round($presentDays + ($halfDays * 0.5), 2);

            $rosterData[] = [
                'employee' => $emp,
                'days' => $dayStatuses,
                'entries' => $entries,
                'summary' => [
                    'total_days' => $totalDays,
                    'working_days' => $workingDays,
                    'days_worked' => $daysWorked,
                    'present_days' => $presentDays,
                    'absent_days' => $absentDays,
                    'half_days' => $halfDays,
                    'missed_punch_days' => $missedPunchDays,
                    'holidays_count' => $holidayDays,
                    'weekly_off_days' => $weeklyOffDaysCount,
                    'lwp_days' => round($leaveDays, 2),
                    'na_days' => $naDays,
                    'worked_hours' => round($workedHours, 2),
                    'late_mins' => $lateMins,
                    'early_mins' => $earlyMins,
                    'ot_mins' => $otMins,
                ],
            ];
        }

        return [
            'dates' => $datesMeta,
            'rows' => $rosterData,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function matrixCell(
        string $date,
        string $code,
        string $status,
        string $pillClass,
        ?AttendanceRecord $rec
    ): array {
        return [
            'date' => $date,
            'code' => $code,
            'status' => $status,
            'pill_class' => $pillClass,
            'punch_in' => $rec?->punch_in,
            'punch_out' => $rec?->punch_out,
            'shift_time' => $rec?->shift_time,
            'worked_hours' => $rec ? (float) $rec->worked_hours : 0,
            'late_mins' => $rec ? (int) $rec->late_mins : 0,
            'early_mins' => $rec ? (int) $rec->early_mins : 0,
            'ot_mins' => $rec ? (int) $rec->ot_mins : 0,
        ];
    }
}
