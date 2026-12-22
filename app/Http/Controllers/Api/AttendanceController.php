<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendanceColumnPreference;
use App\Models\AttendancePunch;
use App\Models\AttendanceRecord;
use App\Models\AttendanceRegularization;
use App\Models\Employee;
use App\Models\Firm;
use App\Services\AttendanceService;
use App\Services\AuditService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class AttendanceController extends Controller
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
        $dateStr = $request->query('date') ?: now()->format('Y-m-d');
        $fromDateInput = $request->query('from_date');
        $toDateInput = $request->query('to_date');
        $firmFilter = $request->query('firm', 'all');
        $deptFilter = $request->query('department', 'all');
        $statusFilter = $request->query('status', 'all');
        $search = $request->query('search', '');
        $empCode = $request->query('employee_id');
        $rawEmpIds = $request->query('employee_ids');
        $selectedEmpIds = [];
        if (is_array($rawEmpIds)) {
            $selectedEmpIds = array_values(array_filter(array_map('intval', $rawEmpIds)));
        } elseif (is_string($rawEmpIds) && trim($rawEmpIds) !== '') {
            $selectedEmpIds = array_values(array_filter(array_map('intval', explode(',', $rawEmpIds))));
        }

        $hasRange = !empty($fromDateInput) && !empty($toDateInput);
        if ($hasRange) {
            try {
                $startDate = Carbon::parse($fromDateInput)->startOfDay();
                $endDate = Carbon::parse($toDateInput)->startOfDay();
            } catch (\Throwable $e) {
                return response()->json(['status' => 'error', 'message' => 'Invalid from_date or to_date parameter.'], 422);
            }
            if ($endDate->lt($startDate)) {
                return response()->json(['status' => 'error', 'message' => 'To Date must be on or after From Date.'], 422);
            }
            if ($startDate->diffInDays($endDate) > 92) {
                return response()->json(['status' => 'error', 'message' => 'Date range cannot exceed 93 days.'], 422);
            }
            $startStr = $startDate->format('Y-m-d');
            $endStr = $endDate->format('Y-m-d');
            $this->attendanceService->reconcilePastMissedPunches();
            $todayStr = Carbon::today()->format('Y-m-d');
            if ($todayStr >= $startStr && $todayStr <= $endStr) {
                $this->attendanceService->syncAttendanceForDate($todayStr);
            }
        } else {
            $startStr = $dateStr;
            $endStr = $dateStr;
            $this->attendanceService->syncAttendanceForDate($dateStr);
        }

        $baseEmpQuery = Employee::attendanceEligible();
        if (!$user->isEmployee() && $firmFilter && $firmFilter !== 'all') {
            $baseEmpQuery->whereHas('firm', fn ($q) => $q->where('name', $firmFilter));
        }
        $employeesList = (clone $baseEmpQuery)->orderBy('name')->get(['id', 'emp_code', 'name', 'department']);

        $query = AttendanceRecord::with(['employee.firm', 'employee.policy', 'employee.shift'])
            ->whereHas('employee', fn ($eq) => $eq->attendanceEligible());

        if ($hasRange) {
            $query->whereBetween('date', [$startStr, $endStr]);
        } else {
            $query->where('date', $dateStr);
        }

        // RBAC: If employee, restricted to own records
        if ($user->isEmployee()) {
            if (!$user->employee) {
                return response()->json(['status' => 'success', 'data' => []]);
            }
            $query->where('employee_id', $user->employee->id);
        } else {
            if ($empCode) {
                $query->whereHas('employee', fn($q) => $q->where('emp_code', $empCode));
            }
            if (!empty($selectedEmpIds)) {
                $query->whereIn('employee_id', $selectedEmpIds);
            }
            if ($firmFilter && $firmFilter !== 'all') {
                $query->whereHas('employee.firm', fn($q) => $q->where('name', $firmFilter));
            }
            if ($deptFilter && $deptFilter !== 'all') {
                $query->whereHas('employee', fn($q) => $q->where('department', $deptFilter));
            }
        }

        if ($statusFilter && $statusFilter !== 'all') {
            $query->where('status', $statusFilter);
        }

        if ($search) {
            $query->whereHas('employee', function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('emp_code', 'like', "%{$search}%")
                  ->orWhere('designation', 'like', "%{$search}%");
            });
        }

        if ($hasRange) {
            $query->orderBy('date', 'desc')->orderBy('employee_id', 'asc');
        }
        $records = $query->get();

        // Attach tracked punches and regularizations keyed cleanly by employee_id + date
        $punchesGrouped = AttendancePunch::whereBetween('punch_time', ["{$startStr} 00:00:00", "{$endStr} 23:59:59"])
            ->orderBy('id', 'asc')
            ->get()
            ->groupBy(fn ($p) => $p->employee_id . '_' . Carbon::parse($p->punch_time)->format('Y-m-d'));

        $arsGrouped = AttendanceRegularization::with(['employee.shift', 'employee.policy'])
            ->whereBetween('date', [$startStr, $endStr])
            ->orderBy('id', 'desc')
            ->get()
            ->groupBy(fn ($ar) => $ar->employee_id . '_' . ($ar->date instanceof Carbon ? $ar->date->format('Y-m-d') : (string) $ar->date));

        $records->each(function ($r) use ($punchesGrouped, $arsGrouped) {
            $recDate = $r->date instanceof Carbon ? $r->date->format('Y-m-d') : (string) $r->date;
            $key = $r->employee_id . '_' . $recDate;
            $r->today_punches = $punchesGrouped->get($key, collect());
            $r->punches_count = $r->today_punches->count();

            $empArs = $arsGrouped->get($key, collect())->map(function ($ar) use ($r) {
                $mins = $this->attendanceService->computeArMinutes($ar, $r);
                return [
                    'id' => $ar->id,
                    'code' => $ar->code,
                    'type' => $ar->type,
                    'status' => $ar->status,
                    'minutes' => $mins,
                    'reason' => $ar->reason,
                    'approved_time' => $ar->approved_time,
                    'req_in' => $ar->req_in,
                    'req_out' => $ar->req_out,
                    'remarks' => $ar->remarks,
                ];
            })->values();
            $r->ar_requests = $empArs;
            $r->ar_minutes = $empArs->sum('minutes');
            $r->ar_reason = $empArs->pluck('reason')->filter()->implode('; ');
        });

        return response()->json([
            'status' => 'success',
            'date' => $hasRange ? null : $dateStr,
            'from_date' => $startStr,
            'to_date' => $endStr,
            'employees_list' => $employeesList,
            'total' => $records->count(),
            'data' => $records,
        ]);
    }

    public function getPunches(Request $request): JsonResponse
    {
        $user = $request->user();
        $dateStr = $request->query('date') ?: now()->format('Y-m-d');
        $empId = $request->query('employee_id');

        if ($user->isEmployee()) {
            $empId = $user->employee?->id;
        }

        $query = AttendancePunch::with(['employee.firm', 'employee.shift'])
            ->whereDate('punch_time', $dateStr)
            ->whereHas('employee', fn ($eq) => $eq->attendanceEligible())
            ->orderBy('id', 'asc');

        if ($empId) {
            $query->where('employee_id', $empId);
        }

        $punches = $query->get();

        return response()->json([
            'status' => 'success',
            'date' => $dateStr,
            'total' => $punches->count(),
            'data' => $punches,
        ]);
    }

    public function history(Request $request): JsonResponse
    {
        $user = $request->user();
        $empId = $request->query('employee_id');
        $monthStr = $request->query('month', now()->format('Y-m'));
        $date = $request->query('date');
        $fromDate = $request->query('from_date');
        $toDate = $request->query('to_date');

        if ($user->isEmployee()) {
            $empId = $user->employee?->id;
        }

        if (!$empId) {
            return response()->json(['status' => 'error', 'message' => 'Employee ID required'], 400);
        }

        $targetEmp = Employee::with('user')->find($empId);
        if (!$targetEmp || $targetEmp->isAttendanceExempt()) {
            return response()->json([
                'status' => 'success',
                'month' => $monthStr,
                'date' => $date,
                'from_date' => $fromDate,
                'to_date' => $toDate,
                'data' => [],
            ]);
        }

        $this->attendanceService->reconcilePastMissedPunches();

        $query = AttendanceRecord::where('employee_id', $empId);
        if ($fromDate && $toDate) {
            if ($fromDate > $toDate) {
                [$fromDate, $toDate] = [$toDate, $fromDate];
            }
            $query->whereBetween('date', [$fromDate, $toDate]);
        } elseif ($fromDate) {
            $query->where('date', '>=', $fromDate);
        } elseif ($toDate) {
            $query->where('date', '<=', $toDate);
        } elseif ($date) {
            $query->where('date', $date);
        } else {
            $query->where('date', 'like', "{$monthStr}%");
        }

        $records = $query->orderBy('date', 'asc')->get();

        return response()->json([
            'status' => 'success',
            'month' => $monthStr,
            'date' => $date,
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'data' => $records,
        ]);
    }

    public function punch(Request $request): JsonResponse
    {
        $request->validate([
            'type' => 'required|in:in,out',
            'time' => 'nullable|string',
            'date' => 'nullable|string',
            'source' => 'nullable|string',
            'latitude' => 'nullable|numeric',
            'longitude' => 'nullable|numeric',
            'gps_meta' => 'nullable|array',
            'employee_id' => 'nullable|exists:employees,id',
        ]);

        $user = $request->user();
        $dateStr = $request->input('date') ?: now()->format('Y-m-d');
        $timeStr = $request->input('time') ?: now()->format('H:i');
        $emp = null;

        if ($user->isEmployee()) {
            $emp = $user->employee;
            if (!$emp) {
                return response()->json(['status' => 'error', 'message' => 'No employee profile linked to user.'], 403);
            }
        } else {
            if ($request->employee_id) {
                $emp = Employee::with('user')->find($request->employee_id);
            } else {
                if ($user->isSuperAdmin()) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Super Admin users are exempt from punch-in and punch-out requirements.',
                    ], 422);
                }
                $emp = $user->employee ?: Employee::attendanceEligible()->first();
            }
        }

        if (!$emp || $emp->isAttendanceExempt()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Super Admin users are exempt from punch-in and punch-out requirements.',
            ], 422);
        }

        try {
            $result = $this->attendanceService->recordPunch(
                $emp,
                $request->type,
                $timeStr,
                $request->input('source', 'Web'),
                $request->latitude !== null ? (float) $request->latitude : null,
                $request->longitude !== null ? (float) $request->longitude : null,
                $request->ip(),
                $dateStr,
                $request->input('gps_meta', [])
            );

            $punchSource = (string) $request->input('source', 'Web');
            $this->auditService->log(
                "Punch {$request->type}",
                'Attendance',
                "Recorded punch-{$request->type} for {$emp->name} at {$timeStr} on {$dateStr} ({$result['geo_status']})",
                $user,
                null,
                ['punch' => $result, 'source' => $punchSource],
                $request->ip(),
                $punchSource
            );

            return response()->json([
                'status' => 'success',
                'message' => "Punch {$request->type} recorded successfully for {$emp->name} on {$dateStr}.",
                'data' => $result,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Admin / HR direct attendance regularization (modify punch in / punch out times for a single day).
     */
    public function regularizeTime(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user || $user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action. Restricted to Admin and HR.'], 403);
        }

        $request->validate([
            'employee_id' => 'required|integer|exists:employees,id',
            'date' => 'required|date_format:Y-m-d',
            'punch_in' => ['nullable', 'string', 'regex:/^\d{1,2}:\d{2}(:\d{2})?$/'],
            'punch_out' => ['nullable', 'string', 'regex:/^\d{1,2}:\d{2}(:\d{2})?$/'],
            'reason' => 'nullable|string|max:500',
        ]);

        $inTime = $request->input('punch_in') ? substr(trim($request->input('punch_in')), 0, 5) : null;
        $outTime = $request->input('punch_out') ? substr(trim($request->input('punch_out')), 0, 5) : null;
        if (!$inTime && !$outTime) {
            return response()->json([
                'status' => 'error',
                'message' => 'Provide at least Punch In time or Punch Out time.',
            ], 422);
        }

        $emp = Employee::with(['firm', 'policy', 'shift', 'user'])->findOrFail($request->integer('employee_id'));
        if (!$user->isSuperAdmin() && $user->employee?->firm_id && $emp->firm_id !== $user->employee->firm_id) {
            return response()->json(['status' => 'error', 'message' => 'Cannot modify attendance for another firm.'], 403);
        }
        if ($emp->isAttendanceExempt()) {
            return response()->json(['status' => 'error', 'message' => 'Super Admin users are exempt from attendance tracking.'], 422);
        }

        $dateStr = $request->string('date')->toString();
        $reason = trim((string) $request->input('reason', '')) ?: 'Attendance time regularized by management';

        $existing = AttendanceRecord::where('employee_id', $emp->id)->where('date', $dateStr)->first();
        $eval = $this->attendanceService->evaluateDayStatus($emp, $dateStr, $inTime, $outTime);

        $updatePayload = [
            'punch_in' => $eval['in_time'],
            'punch_out' => $eval['out_time'],
            'worked_mins' => $eval['worked_mins'],
            'worked_hours' => $eval['worked_hours'],
            'late_mins' => $eval['late_mins'],
            'early_mins' => $eval['early_mins'],
            'ot_mins' => $eval['ot_mins'],
            'approved_early' => $eval['approved_early'] ?? false,
            'approved_late' => $eval['approved_late'] ?? false,
            'status' => $eval['status'],
            'code' => $eval['code'],
            'pill_class' => $eval['pill_class'],
            'source' => 'Regularized',
            'geo_status' => $existing?->geo_status ?: ($emp->geo_enabled ? 'Inside fence' : 'Fence off'),
            'shift_time' => $eval['shift_time'],
            'is_holiday' => $eval['is_holiday'],
            'is_weekly_off' => $eval['is_weekly_off'],
            'is_on_leave' => $eval['is_on_leave'],
            'is_half_day' => $eval['is_half_day'],
            'is_absent' => $eval['is_absent'],
            'is_msp' => $eval['is_msp'],
            'is_present' => $eval['is_present'],
            'leave_reason' => $eval['leave_reason'],
            'holiday_name' => $eval['holiday_name'],
        ];
        if (Schema::hasColumn('attendance_records', 'manual_override')) {
            $updatePayload['manual_override'] = true;
        }

        $rec = AttendanceRecord::updateOrCreate(
            ['employee_id' => $emp->id, 'date' => $dateStr],
            $updatePayload
        );

        $arCode = 'AR-' . (500 + AttendanceRegularization::count() + 1);
        AttendanceRegularization::updateOrCreate(
            ['employee_id' => $emp->id, 'date' => $dateStr, 'type' => 'regularization'],
            [
                'code' => $arCode,
                'req_in' => $inTime,
                'req_out' => $outTime,
                'actual_in' => $existing?->punch_in,
                'actual_out' => $existing?->punch_out,
                'reason' => $reason,
                'status' => 'Approved',
                'reviewed_by' => $user->id,
                'reviewed_at' => now(),
                'remarks' => "Time modified directly: In " . ($inTime ?: '—') . " / Out " . ($outTime ?: '—'),
            ]
        );

        $this->auditService->log(
            'Attendance Time Regularized',
            'Attendance',
            "Modified attendance time for {$emp->name} ({$emp->emp_code}) on {$dateStr}: In " . ($inTime ?: '—') . ", Out " . ($outTime ?: '—') . " ({$reason}).",
            $user,
            $existing ? ['punch_in' => $existing->punch_in, 'punch_out' => $existing->punch_out, 'status' => $existing->status] : null,
            ['punch_in' => $rec->punch_in, 'punch_out' => $rec->punch_out, 'status' => $rec->status, 'reason' => $reason],
            $request->ip()
        );

        return response()->json([
            'status' => 'success',
            'message' => "Attendance updated for {$emp->name} on {$dateStr}.",
            'data' => $rec->load(['employee.firm', 'employee.policy', 'employee.shift']),
        ]);
    }

    public function reprocess(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user || !$user->canManageHr()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only Administrators or HR managers can re-process attendance.',
            ], 403);
        }

        $validated = $request->validate([
            'date' => 'nullable|date',
            'from_date' => 'nullable|date',
            'to_date' => 'nullable|date',
            'employee_ids' => 'nullable|array',
            'employee_ids.*' => 'integer|exists:employees,id',
            'firm' => 'nullable',
        ]);

        if (!empty($validated['from_date']) || !empty($validated['to_date'])) {
            $fromCarbon = Carbon::parse($validated['from_date'] ?? $validated['to_date'])->startOfDay();
            $toCarbon = Carbon::parse($validated['to_date'] ?? $validated['from_date'])->startOfDay();
        } else {
            $singleDate = $validated['date'] ?? now()->format('Y-m-d');
            $fromCarbon = Carbon::parse($singleDate)->startOfDay();
            $toCarbon = Carbon::parse($singleDate)->startOfDay();
        }

        if ($toCarbon->lt($fromCarbon)) {
            return response()->json([
                'status' => 'error',
                'message' => 'To Date must be on or after From Date.',
            ], 422);
        }

        if ($fromCarbon->diffInDays($toCarbon) > 92) {
            return response()->json([
                'status' => 'error',
                'message' => 'Re-process date range cannot exceed 93 days.',
            ], 422);
        }

        $firmId = null;
        if (!$user->isSuperAdmin() && $user->employee?->firm_id) {
            $firmId = (int) $user->employee->firm_id;
        } else {
            $firmInput = $request->input('firm');
            if ($firmInput && $firmInput !== 'all') {
                if (is_numeric($firmInput)) {
                    $firmId = (int) $firmInput;
                } else {
                    $firmModel = Firm::where('name', $firmInput)->first();
                    if ($firmModel) {
                        $firmId = (int) $firmModel->id;
                    }
                }
            }
        }

        $employeeIds = $validated['employee_ids'] ?? null;
        if (is_array($employeeIds)) {
            $employeeIds = array_values(array_filter(array_map('intval', $employeeIds)));
        }

        $fromStr = $fromCarbon->format('Y-m-d');
        $toStr = $toCarbon->format('Y-m-d');

        $result = $this->attendanceService->reprocessAttendanceRange(
            $fromStr,
            $toStr,
            !empty($employeeIds) ? $employeeIds : null,
            $firmId
        );

        $scopeLabel = $fromStr === $toStr ? $fromStr : "{$fromStr} to {$toStr}";
        $this->auditService->log(
            'Attendance Re-processed',
            'Attendance',
            "Re-processed {$result['records_processed']} attendance record(s) across {$result['days_processed']} day(s) ({$scopeLabel}) for {$result['employees_count']} employee(s).",
            $user,
            null,
            $result,
            $request->ip()
        );

        return response()->json([
            'status' => 'success',
            'message' => "Re-processed {$result['records_processed']} attendance record(s) across {$result['days_processed']} day(s).",
            'data' => $result,
        ]);
    }

    public function getColumns(Request $request): JsonResponse
    {
        $user = $request->user();
        $pref = AttendanceColumnPreference::where('user_id', $user->id)->first();

        $defaultColumns = [
            'emp' => ['label' => 'ID / Name', 'visible' => true, 'locked' => true],
            'designation' => ['label' => 'Designation', 'visible' => true],
            'department' => ['label' => 'Department', 'visible' => true],
            'location' => ['label' => 'Location', 'visible' => true],
            'firm' => ['label' => 'Firm', 'visible' => true],
            'geoMapping' => ['label' => 'Geo mapping', 'visible' => false],
            'source' => ['label' => 'Source', 'visible' => false],
            'policy' => ['label' => 'Policy', 'visible' => true],
            'shiftTime' => ['label' => 'Shift time', 'visible' => true],
            'inTime' => ['label' => 'In time', 'visible' => true],
            'outTime' => ['label' => 'Out time', 'visible' => true],
            'punches' => ['label' => 'Punch Log', 'visible' => true],
            'msp' => ['label' => 'MSP', 'visible' => true],
            'absent' => ['label' => 'Absent', 'visible' => true],
            'present' => ['label' => 'Present', 'visible' => true],
            'halfDay' => ['label' => 'Half day', 'visible' => true],
            'holiday' => ['label' => 'Holiday', 'visible' => true],
        ];

        return response()->json([
            'status' => 'success',
            'columns' => $pref ? $pref->columns_config : $defaultColumns,
        ]);
    }

    public function saveColumns(Request $request): JsonResponse
    {
        $request->validate([
            'columns' => 'required|array',
        ]);

        $user = $request->user();
        $pref = AttendanceColumnPreference::updateOrCreate(
            ['user_id' => $user->id],
            ['columns_config' => $request->columns]
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Attendance column preferences updated.',
            'columns' => $pref->columns_config,
        ]);
    }
}
