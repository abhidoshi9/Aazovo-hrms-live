<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\AttendancePunch;
use App\Models\AttendanceRecord;
use App\Models\AttendanceRegularization;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\Policy;
use App\Models\PolicyAssignment;
use App\Models\PolicyVersion;
use App\Models\Shift;
use App\Models\WeeklyOff;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AttendanceService
{
    protected GeoFenceService $geoFenceService;

    public function __construct(GeoFenceService $geoFenceService)
    {
        $this->geoFenceService = $geoFenceService;
    }

    public function timeToMins(?string $tStr): int
    {
        if (!$tStr) {
            return 0;
        }
        // If string contains space (datetime e.g. "2026-11-20 09:30:00"), extract time part
        if (str_contains($tStr, ' ')) {
            $parts = explode(' ', trim($tStr));
            $tStr = end($parts);
        }
        // If string does not contain a colon or is a date like "2026-11-20", return 0
        if (!str_contains($tStr, ':')) {
            return 0;
        }
        $parts = explode(':', $tStr);
        $hours = (int) ($parts[0] ?? 0);
        $minutes = (int) ($parts[1] ?? 0);
        if ($hours > 24) {
            return 0;
        }
        return $hours * 60 + $minutes;
    }

    public function minsToTime(?int $mins): string
    {
        if ($mins === null || is_nan($mins)) {
            return '—';
        }
        $h = floor($mins / 60);
        $m = $mins % 60;
        return sprintf('%02d:%02d', $h, $m);
    }

    public function resolveEffectiveAssignment(Employee $emp, ?string $dateStr = null): ?PolicyAssignment
    {
        if (!$dateStr || !Schema::hasTable('policy_assignments') || !Schema::hasTable('policy_versions')) {
            return null;
        }

        return PolicyAssignment::with(['policy', 'policyVersion.shift'])
            ->where('employee_id', $emp->id)
            ->whereDate('effective_from', '<=', $dateStr)
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();
    }

    public function getEffectivePolicy(Employee $emp, ?string $dateStr = null): Policy
    {
        $assignment = $this->resolveEffectiveAssignment($emp, $dateStr);
        if ($assignment) {
            if ($assignment->policyVersion) {
                $ver = $assignment->policyVersion;
                $pol = new Policy([
                    'code' => $assignment->policy?->code,
                    'name' => $ver->name,
                    'shift_id' => $ver->shift_id,
                    'late_grace' => $ver->late_grace,
                    'early_grace' => $ver->early_grace,
                    'half_day_hours' => $ver->half_day_hours,
                    'full_day_hours' => $ver->full_day_hours,
                    'ot_grace' => $ver->ot_grace,
                    'min_ot_mins' => $ver->min_ot_mins,
                    'applicability' => $ver->applicability,
                    'effective_from' => $ver->effective_from,
                ]);
                $pol->id = $assignment->policy_id;
                $pol->exists = true;
                if ($ver->shift) {
                    $pol->setRelation('shift', $ver->shift);
                }
                return $pol;
            }
            if ($assignment->policy) {
                return $assignment->policy;
            }
        }

        if ($emp->policy_id) {
            if ($dateStr && Schema::hasTable('policy_versions')) {
                $ver = PolicyVersion::with('shift')
                    ->where('policy_id', $emp->policy_id)
                    ->whereDate('effective_from', '<=', $dateStr)
                    ->orderByDesc('effective_from')
                    ->orderByDesc('id')
                    ->first();
                if ($ver) {
                    $pol = new Policy([
                        'code' => $emp->policy?->code,
                        'name' => $ver->name,
                        'shift_id' => $ver->shift_id,
                        'late_grace' => $ver->late_grace,
                        'early_grace' => $ver->early_grace,
                        'half_day_hours' => $ver->half_day_hours,
                        'full_day_hours' => $ver->full_day_hours,
                        'ot_grace' => $ver->ot_grace,
                        'min_ot_mins' => $ver->min_ot_mins,
                        'applicability' => $ver->applicability,
                        'effective_from' => $ver->effective_from,
                    ]);
                    $pol->id = $emp->policy_id;
                    $pol->exists = true;
                    return $pol;
                }
            }
            $policy = Policy::find($emp->policy_id);
            if ($policy) {
                return $policy;
            }
        }
        $lateGrace = (int) AppSetting::get('late_grace_mins', 15);
        $earlyGrace = (int) AppSetting::get('early_grace_mins', 0);
        $otGrace = (int) AppSetting::get('overtime_grace_mins', 30);
        $minOt = (int) AppSetting::get('min_ot_mins', 0);

        return Policy::first() ?? new Policy([
            'late_grace' => $lateGrace,
            'early_grace' => $earlyGrace,
            'half_day_hours' => 4,
            'full_day_hours' => 8,
            'ot_grace' => $otGrace,
            'min_ot_mins' => $minOt,
        ]);
    }

    public function getEffectiveShift(Employee $emp, ?string $dateStr = null): Shift
    {
        $assignment = $this->resolveEffectiveAssignment($emp, $dateStr);
        if ($assignment) {
            $pol = $this->getEffectivePolicy($emp, $dateStr);
            if ($pol->shift_id) {
                $shift = Shift::find($pol->shift_id);
                if ($shift) {
                    return $shift;
                }
            }
        }
        if ($emp->shift_id) {
            $shift = Shift::find($emp->shift_id);
            if ($shift) {
                return $shift;
            }
        }
        $policy = $this->getEffectivePolicy($emp, $dateStr);
        if ($policy->shift_id) {
            $shift = Shift::find($policy->shift_id);
            if ($shift) {
                return $shift;
            }
        }
        $startTime = AppSetting::get('office_start_time', '10:00');
        $endTime = AppSetting::get('office_closing_time', '19:30');

        return Shift::first() ?? new Shift(['name' => 'General shift', 'start_time' => $startTime, 'end_time' => $endTime]);
    }

    /**
     * Compute approved/requested AR minutes relative to the employee's effective shift.
     */
    public function computeArMinutes(AttendanceRegularization $ar, ?AttendanceRecord $record = null): int
    {
        $emp = $ar->employee;
        if (!$emp) {
            return 0;
        }
        $shift = $this->getEffectiveShift($emp);
        $officeStart = AppSetting::get('office_start_time', '10:00');
        $officeEnd = AppSetting::get('office_closing_time', '19:30');
        if ($shift && $shift->code && $shift->code !== 'shift-gen' && !str_contains(strtolower($shift->name), 'general')) {
            $shiftStartStr = $shift->start_time;
            $shiftEndStr = $shift->end_time;
        } else {
            $shiftStartStr = $officeStart;
            $shiftEndStr = $officeEnd;
        }
        $shiftStartM = $this->timeToMins($shiftStartStr);
        $shiftEndM = $this->timeToMins($shiftEndStr);

        if ($ar->type === 'late_arrival') {
            $refTime = $ar->approved_time ?: ($ar->req_in ?: $record?->punch_in);
            return $refTime ? max(0, $this->timeToMins($refTime) - $shiftStartM) : 0;
        }

        if ($ar->type === 'early_departure' || $ar->type === 'out_time_exception') {
            $refTime = $ar->approved_time ?: ($ar->req_out ?: $record?->punch_out);
            if ($refTime) {
                return max(0, $shiftEndM - $this->timeToMins($refTime));
            }
            // If user forgot to punch out (out time blank), calculate shift duration balance from in_time if available
            $inRef = $ar->req_in ?: $record?->punch_in;
            if ($inRef) {
                return max(0, $shiftEndM - max($shiftStartM, $this->timeToMins($inRef)));
            }
            return 0;
        }

        // Missed punch / general regularization
        $inStr = $ar->req_in ?: $record?->punch_in;
        $outStr = $ar->req_out ?: $record?->punch_out;
        if ($inStr && $outStr) {
            return max(0, $this->timeToMins($outStr) - $this->timeToMins($inStr));
        }
        if ($inStr && !$outStr) {
            return max(0, $shiftEndM - max($shiftStartM, $this->timeToMins($inStr)));
        }
        if (!$inStr && $outStr) {
            return max(0, min($shiftEndM, $this->timeToMins($outStr)) - $shiftStartM);
        }
        return 0;
    }

    public function isHoliday(string $dateStr, string $firmName): ?Holiday
    {
        return Holiday::where('date', $dateStr)
            ->where(function ($q) use ($firmName) {
                $q->where('applies_to', 'all')
                  ->orWhere('applies_to', $firmName);
            })
            ->first();
    }

    public function isWeeklyOff(string $dateStr): bool
    {
        $d = Carbon::parse($dateStr);
        $dayOfWeek = $d->dayOfWeek; // 0: Sunday, 6: Saturday
        return WeeklyOff::where('day_of_week', $dayOfWeek)
            ->where('is_active', true)
            ->exists();
    }

    public function getApprovedLeaveForDate(int $empId, string $dateStr): ?LeaveRequest
    {
        return LeaveRequest::where('employee_id', $empId)
            ->where('status', 'Approved')
            ->where('from_date', '<=', $dateStr)
            ->where('to_date', '>=', $dateStr)
            ->first();
    }

    public function evaluateDayStatus(
        Employee $emp,
        string $dateStr,
        ?string $inOverride = null,
        ?string $outOverride = null,
        bool $useEmployeeFallback = false
    ): array {
        $firmName = $emp->firm ? $emp->firm->name : '';

        // 1. Holiday
        $hol = $this->isHoliday($dateStr, $firmName);
        if ($hol) {
            return [
                'status' => 'Holiday',
                'code' => 'HOL',
                'pill_class' => 'pill-holiday',
                'is_holiday' => true,
                'is_weekly_off' => false,
                'is_on_leave' => false,
                'is_present' => false,
                'is_absent' => false,
                'is_half_day' => false,
                'is_msp' => false,
                'holiday_name' => $hol->name,
                'leave_reason' => null,
                'in_time' => null,
                'out_time' => null,
                'worked_mins' => 0,
                'worked_hours' => 0,
                'late_mins' => 0,
                'early_mins' => 0,
                'ot_mins' => 0,
                'shift_time' => null,
            ];
        }

        // 2. Weekly Off
        if ($this->isWeeklyOff($dateStr)) {
            return [
                'status' => 'Weekly off',
                'code' => 'WO',
                'pill_class' => 'pill-off',
                'is_holiday' => false,
                'is_weekly_off' => true,
                'is_on_leave' => false,
                'is_present' => false,
                'is_absent' => false,
                'is_half_day' => false,
                'is_msp' => false,
                'holiday_name' => null,
                'leave_reason' => null,
                'in_time' => null,
                'out_time' => null,
                'worked_mins' => 0,
                'worked_hours' => 0,
                'late_mins' => 0,
                'early_mins' => 0,
                'ot_mins' => 0,
                'shift_time' => null,
            ];
        }

        // 3. Approved Leave
        $approvedLeave = $this->getApprovedLeaveForDate($emp->id, $dateStr);
        if ($approvedLeave) {
            if ($approvedLeave->half_day) {
                return [
                    'status' => 'Half day',
                    'code' => 'H',
                    'pill_class' => 'pill-halfday',
                    'is_holiday' => false,
                    'is_weekly_off' => false,
                    'is_on_leave' => true,
                    'is_present' => false,
                    'is_absent' => false,
                    'is_half_day' => true,
                    'is_msp' => false,
                    'holiday_name' => null,
                    'leave_reason' => $approvedLeave->reason,
                    'in_time' => null,
                    'out_time' => null,
                    'worked_mins' => 0,
                    'worked_hours' => 0,
                    'late_mins' => 0,
                    'early_mins' => 0,
                    'ot_mins' => 0,
                    'shift_time' => null,
                ];
            }

            return [
                'status' => 'On leave',
                'code' => 'L',
                'pill_class' => 'pill-leave',
                'is_holiday' => false,
                'is_weekly_off' => false,
                'is_on_leave' => true,
                'is_present' => false,
                'is_absent' => false,
                'is_half_day' => false,
                'is_msp' => false,
                'holiday_name' => null,
                'leave_reason' => $approvedLeave->reason,
                'in_time' => null,
                'out_time' => null,
                'worked_mins' => 0,
                'worked_hours' => 0,
                'late_mins' => 0,
                'early_mins' => 0,
                'ot_mins' => 0,
                'shift_time' => null,
            ];
        }

        // 4. Daily Punches (strictly per-date unless legacy caller explicitly enables fallback)
        $inTime = $inOverride ?? ($useEmployeeFallback ? $emp->punch_in : null);
        $outTime = $outOverride ?? ($useEmployeeFallback ? $emp->punch_out : null);

        $policy = $this->getEffectivePolicy($emp, $dateStr);
        $shift = $this->getEffectiveShift($emp, $dateStr);

        // No in and no out punch
        if (!$inTime && !$outTime) {
            return [
                'status' => 'Absent',
                'code' => 'A',
                'pill_class' => 'pill-absent',
                'is_holiday' => false,
                'is_weekly_off' => false,
                'is_on_leave' => false,
                'is_present' => false,
                'is_absent' => true,
                'is_half_day' => false,
                'is_msp' => false,
                'holiday_name' => null,
                'leave_reason' => null,
                'in_time' => null,
                'out_time' => null,
                'worked_mins' => 0,
                'worked_hours' => 0,
                'late_mins' => 0,
                'early_mins' => 0,
                'ot_mins' => 0,
                'shift_time' => "{$shift->start_time}–{$shift->end_time}",
            ];
        }

        // Single punch -> If punch in recorded without punch out:
        // Show in_time and leave out_time blank (null). Mark Present if active today OR has approved Out Time Exception / Early Departure.
        if ($inTime && !$outTime) {
            $targetDay = Carbon::parse($dateStr)->startOfDay();
            $isTodayOrFuture = $targetDay->gte(Carbon::today()->startOfDay());

            $inM = $this->timeToMins($inTime);
            $shiftStartStr = AppSetting::get('office_start_time', '10:00');
            if ($shift && $shift->code && $shift->code !== 'shift-gen' && !str_contains(strtolower($shift->name), 'general')) {
                $shiftStartStr = $shift->start_time;
            }
            $shiftStartM = $this->timeToMins($shiftStartStr);
            $lateGrace = (int) ($policy->late_grace ?? AppSetting::get('late_grace_mins', 15));
            $actualLateMins = max(0, $inM - $shiftStartM);

            // Check for approved late arrival
            $approvedLate = AttendanceRegularization::where('employee_id', $emp->id)
                ->where('date', $dateStr)
                ->where('type', 'late_arrival')
                ->where('status', 'Approved')
                ->first();

            // Check for approved out-time exception (forgot to punch out) or early departure
            $approvedOutException = AttendanceRegularization::where('employee_id', $emp->id)
                ->where('date', $dateStr)
                ->whereIn('type', ['out_time_exception', 'early_departure'])
                ->where('status', 'Approved')
                ->first();

            $lateMins = 0;
            if ($approvedLate) {
                if ($approvedLate->approved_time) {
                    $appLateM = $this->timeToMins($approvedLate->approved_time);
                    if ($inM > $appLateM) {
                        $lateMins = max(0, ($inM - $appLateM) - $lateGrace);
                    }
                } else {
                    $lateMins = 0;
                }
            } else {
                $lateMins = max(0, $actualLateMins - $lateGrace);
            }

            if ($isTodayOrFuture || $approvedOutException) {
                return [
                    'status' => 'Present',
                    'code' => 'P',
                    'pill_class' => 'pill-present',
                    'is_holiday' => false,
                    'is_weekly_off' => false,
                    'is_on_leave' => false,
                    'is_present' => true,
                    'is_absent' => false,
                    'is_half_day' => false,
                    'is_msp' => false,
                    'holiday_name' => null,
                    'leave_reason' => null,
                    'in_time' => $inTime,
                    'out_time' => null,
                    'worked_mins' => 0,
                    'worked_hours' => 0,
                    'late_mins' => $lateMins,
                    'early_mins' => 0,
                    'ot_mins' => 0,
                    'shift_time' => "{$shift->start_time}–{$shift->end_time}",
                    'approved_early' => (bool) $approvedOutException,
                    'approved_late' => (bool) $approvedLate,
                ];
            }

            return [
                'status' => 'Missed punch',
                'code' => 'M',
                'pill_class' => 'pill-msp',
                'is_holiday' => false,
                'is_weekly_off' => false,
                'is_on_leave' => false,
                'is_present' => false,
                'is_absent' => false,
                'is_half_day' => false,
                'is_msp' => true,
                'holiday_name' => null,
                'leave_reason' => null,
                'in_time' => $inTime,
                'out_time' => null,
                'worked_mins' => 0,
                'worked_hours' => 0,
                'late_mins' => $lateMins,
                'early_mins' => 0,
                'ot_mins' => 0,
                'shift_time' => "{$shift->start_time}–{$shift->end_time}",
                'approved_early' => false,
                'approved_late' => (bool) $approvedLate,
            ];
        }

        if (!$inTime && $outTime) {
            return [
                'status' => 'Missed punch',
                'code' => 'M',
                'pill_class' => 'pill-msp',
                'is_holiday' => false,
                'is_weekly_off' => false,
                'is_on_leave' => false,
                'is_present' => false,
                'is_absent' => false,
                'is_half_day' => false,
                'is_msp' => true,
                'holiday_name' => null,
                'leave_reason' => null,
                'in_time' => null,
                'out_time' => $outTime,
                'worked_mins' => 0,
                'worked_hours' => 0,
                'late_mins' => 0,
                'early_mins' => 0,
                'ot_mins' => 0,
                'shift_time' => "{$shift->start_time}–{$shift->end_time}",
                'approved_early' => false,
                'approved_late' => false,
            ];
        }

        // Both punches present (supports both day shifts and overnight shifts where shift_end < shift_start)
        $inM = $this->timeToMins($inTime);
        $outM = $this->timeToMins($outTime);

        // Fetch dynamic grace settings from date-effective Policy with AppSetting fallback
        $officeStartTime = AppSetting::get('office_start_time', '10:00');
        $officeClosingTime = AppSetting::get('office_closing_time', '19:30');
        $lateGrace = (int) ($policy->late_grace ?? AppSetting::get('late_grace_mins', 15));
        $earlyGrace = (int) ($policy->early_grace ?? AppSetting::get('early_grace_mins', 0));
        $otGrace = (int) ($policy->ot_grace ?? AppSetting::get('overtime_grace_mins', 30));
        $minOtMins = (int) ($policy->min_ot_mins ?? AppSetting::get('min_ot_mins', 0));

        // If employee has a specific individual shift (not general office shift), use that
        if ($shift && $shift->code && $shift->code !== 'shift-gen' && !str_contains(strtolower($shift->name), 'general')) {
            $shiftStartStr = $shift->start_time;
            $shiftEndStr = $shift->end_time;
        } else {
            $shiftStartStr = $officeStartTime;
            $shiftEndStr = $officeClosingTime;
        }

        $shiftStartM = $this->timeToMins($shiftStartStr);
        $shiftEndM = $this->timeToMins($shiftEndStr);
        $isOvernightShift = $shiftEndM < $shiftStartM;

        if ($isOvernightShift) {
            $shiftEndNormM = $shiftEndM + 1440;
            $inNormM = $inM < ($shiftStartM - 360) ? $inM + 1440 : $inM;
            $outNormM = $outM <= $inNormM ? $outM + 1440 : $outM;
        } else {
            $shiftEndNormM = $shiftEndM;
            $inNormM = $inM;
            $outNormM = $outM;
        }

        $workedMins = max(0, $outNormM - $inNormM);
        $workedHours = $workedMins / 60;

        // Check for approved attendance exceptions on this date
        $approvedLate = AttendanceRegularization::where('employee_id', $emp->id)
            ->where('date', $dateStr)
            ->where('type', 'late_arrival')
            ->where('status', 'Approved')
            ->first();

        $approvedEarly = AttendanceRegularization::where('employee_id', $emp->id)
            ->where('date', $dateStr)
            ->whereIn('type', ['early_departure', 'out_time_exception'])
            ->where('status', 'Approved')
            ->first();

        // 1. Late minutes calculation
        // Formula: Deductible Late Minutes = max(0, Actual Late Minutes - Grace Period)
        $actualLateMins = max(0, $inNormM - $shiftStartM);
        $lateMins = 0;
        if ($approvedLate) {
            // If approved departure/arrival time specified:
            if ($approvedLate->approved_time) {
                $appLateM = $this->timeToMins($approvedLate->approved_time);
                if ($isOvernightShift && $appLateM < ($shiftStartM - 360)) {
                    $appLateM += 1440;
                }
                if ($inNormM > $appLateM) {
                    $lateMins = max(0, ($inNormM - $appLateM) - $lateGrace);
                }
            } else {
                $lateMins = 0; // Blanket approval
            }
        } else {
            $lateMins = max(0, $actualLateMins - $lateGrace);
        }

        // 2. Early departure calculation
        // Formula: Deductible Early Minutes = max(0, Actual Early Minutes - Grace Period)
        $actualEarlyMins = max(0, $shiftEndNormM - $outNormM);
        $earlyMins = 0;
        if ($approvedEarly) {
            if ($approvedEarly->approved_time) {
                $appEarlyM = $this->timeToMins($approvedEarly->approved_time);
                if ($isOvernightShift && $appEarlyM < ($shiftStartM - 360)) {
                    $appEarlyM += 1440;
                }
                if ($outNormM < $appEarlyM) {
                    $earlyMins = max(0, ($appEarlyM - $outNormM) - $earlyGrace);
                }
            } else {
                $earlyMins = 0; // Blanket approval
            }
        } else {
            $earlyMins = max(0, $actualEarlyMins - $earlyGrace);
        }

        // 3. Overtime calculation
        // Formula: Eligible Overtime Minutes = Actual Time Beyond Office Closing - Overtime Grace Period
        $actualBeyondClose = max(0, $outNormM - $shiftEndNormM);
        $rawOt = max(0, $actualBeyondClose - $otGrace);
        $otMins = $rawOt >= $minOtMins ? $rawOt : 0;

        // Completed punch-in + punch-out on a working day always counts as Present;
        // time shortfalls are deducted solely via late_mins / early_mins (never double-cut as Half Day / Absent).
        $status = 'Present';
        $code = 'P';
        $pillClass = 'pill-present';
        $isPresent = true;
        $isHalfDay = false;
        $isAbsent = false;

        return [
            'status' => $status,
            'code' => $code,
            'pill_class' => $pillClass,
            'is_holiday' => false,
            'is_weekly_off' => false,
            'is_on_leave' => false,
            'is_present' => $isPresent,
            'is_half_day' => $isHalfDay,
            'is_absent' => $isAbsent,
            'is_msp' => false,
            'approved_early' => (bool) $approvedEarly,
            'approved_late' => (bool) $approvedLate,
            'holiday_name' => null,
            'leave_reason' => null,
            'in_time' => $inTime,
            'out_time' => $outTime,
            'worked_mins' => $workedMins,
            'worked_hours' => round($workedHours, 2),
            'late_mins' => $lateMins,
            'early_mins' => $earlyMins,
            'ot_mins' => $otMins,
            'shift_time' => "{$shift->start_time}–{$shift->end_time}",
        ];
    }

    /**
     * Re-evaluate stored AttendanceRecord rows from a given effective date onward
     * for specific employees using date-scoped policy and shift resolution.
     */
    public function recalculateEmployeeAttendanceFromDate(array $employeeIds, string $fromDate, ?string $toDate = null): int
    {
        if (empty($employeeIds)) {
            return 0;
        }

        $query = AttendanceRecord::with('employee.firm')
            ->whereIn('employee_id', array_map('intval', $employeeIds))
            ->whereDate('date', '>=', $fromDate);

        if ($toDate) {
            $query->whereDate('date', '<=', $toDate);
        }

        $records = $query->get();
        $updated = 0;

        foreach ($records as $rec) {
            if (!$rec->employee) {
                continue;
            }
            $dateStr = $rec->date instanceof Carbon ? $rec->date->format('Y-m-d') : (string) $rec->date;
            $eval = $this->evaluateDayStatus(
                $rec->employee,
                $dateStr,
                $rec->punch_in,
                $rec->punch_out,
                false
            );
            $rec->update([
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
            ]);
            $updated++;
        }

        return $updated;
    }

    /**
     * Reconcile past dates where an employee punched in without punching out before midnight,
     * transitioning stale "Present" rows cleanly to "Missed punch" ("Punch Out Missed").
     */
    public function reconcilePastMissedPunches(?string $beforeDateStr = null): int
    {
        $cutoffDate = $beforeDateStr ?: Carbon::today()->format('Y-m-d');
        $todayStr = Carbon::today()->format('Y-m-d');
        if ($cutoffDate > $todayStr) {
            $cutoffDate = $todayStr;
        }

        $openPastRecords = AttendanceRecord::with(['employee.firm', 'employee.policy', 'employee.shift'])
            ->where('date', '<', $cutoffDate)
            ->where('is_present', true)
            ->whereNotNull('punch_in')
            ->whereNull('punch_out')
            ->get();

        $updated = 0;
        foreach ($openPastRecords as $rec) {
            if (!$rec->employee || $rec->employee->isAttendanceExempt()) {
                continue;
            }
            $pastDateStr = $rec->date instanceof Carbon ? $rec->date->format('Y-m-d') : (string) $rec->date;
            $eval = $this->evaluateDayStatus($rec->employee, $pastDateStr, $rec->punch_in, null);
            if ($eval['status'] !== $rec->status || $eval['is_msp'] !== (bool) $rec->is_msp) {
                $rec->fill([
                    'status' => $eval['status'],
                    'code' => $eval['code'],
                    'pill_class' => $eval['pill_class'],
                    'is_present' => $eval['is_present'],
                    'is_absent' => $eval['is_absent'],
                    'is_half_day' => $eval['is_half_day'],
                    'is_msp' => $eval['is_msp'],
                    'approved_early' => $eval['approved_early'] ?? false,
                    'approved_late' => $eval['approved_late'] ?? false,
                    'late_mins' => $eval['late_mins'],
                ]);
                $rec->save();
                $updated++;
            }
        }

        return $updated;
    }

    /**
     * Return the employee's most recent missed punch-out day prior to $beforeDateStr, if any.
     */
    public function getPreviousMissedCheckout(int $empId, string $beforeDateStr): ?array
    {
        $prevMissed = AttendanceRecord::where('employee_id', $empId)
            ->where('date', '<', $beforeDateStr)
            ->whereNotNull('punch_in')
            ->whereNull('punch_out')
            ->where('is_msp', true)
            ->orderByDesc('date')
            ->first();

        if (!$prevMissed) {
            return null;
        }

        $missedDate = $prevMissed->date instanceof Carbon
            ? $prevMissed->date->format('Y-m-d')
            : (string) $prevMissed->date;

        return [
            'date' => $missedDate,
            'punch_in' => $prevMissed->punch_in,
            'status' => 'Punch Out Missed',
        ];
    }

    public function syncAttendanceForDate(string $dateStr, ?int $firmId = null): array
    {
        $this->reconcilePastMissedPunches();

        // Super Admin accounts are excluded from attendance processing via Employee::attendanceEligible()
        // without deleting or altering any historical attendance records.
        $query = Employee::attendanceEligible()->with(['firm', 'policy', 'shift']);
        if ($firmId) {
            $query->where('firm_id', $firmId);
        }
        $employees = $query->get();

        return $this->syncDateForEmployees($dateStr, $employees);
    }

    /**
     * Re-process attendance across a date range (or single date) for eligible employees,
     * optionally scoped to a firm and/or specific employee IDs.
     */
    public function reprocessAttendanceRange(
        string $fromDate,
        string $toDate,
        ?array $employeeIds = null,
        ?int $firmId = null
    ): array {
        $this->reconcilePastMissedPunches();

        $query = Employee::attendanceEligible()->with(['firm', 'policy', 'shift']);
        if ($firmId) {
            $query->where('firm_id', $firmId);
        }
        if (!empty($employeeIds)) {
            $query->whereIn('id', array_values(array_unique(array_map('intval', $employeeIds))));
        }
        $employees = $query->get();

        $daysProcessed = 0;
        $recordsProcessed = 0;

        DB::transaction(function () use ($fromDate, $toDate, $employees, &$daysProcessed, &$recordsProcessed) {
            $cursor = Carbon::parse($fromDate)->startOfDay();
            $end = Carbon::parse($toDate)->startOfDay();

            while ($cursor->lte($end)) {
                $dateStr = $cursor->format('Y-m-d');
                $synced = $this->syncDateForEmployees($dateStr, $employees);
                $daysProcessed++;
                $recordsProcessed += count($synced);
                $cursor->addDay();
            }
        });

        return [
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'days_processed' => $daysProcessed,
            'records_processed' => $recordsProcessed,
            'employees_count' => $employees->count(),
        ];
    }

    protected function syncDateForEmployees(string $dateStr, Collection $employees): array
    {
        if ($employees->isEmpty()) {
            return [];
        }

        $employeeIds = $employees->pluck('id')->all();

        $punchesForDate = AttendancePunch::whereDate('punch_time', $dateStr)
            ->whereIn('employee_id', $employeeIds)
            ->orderBy('id', 'asc')
            ->get()
            ->groupBy('employee_id');

        $existingByEmp = AttendanceRecord::where('date', $dateStr)
            ->whereIn('employee_id', $employeeIds)
            ->get()
            ->keyBy('employee_id');

        $records = [];

        foreach ($employees as $emp) {
            $existing = $existingByEmp->get($emp->id);
            $dayPunches = $punchesForDate->get($emp->id, collect());

            // Derive daily punches strictly from $dateStr's AttendancePunch logs (or ZKT/manual override records),
            // never falling back to previous days' global $emp->punch_in / $emp->punch_out columns.
            $inTime = null;
            $outTime = null;
            if ($existing && $existing->manual_override) {
                $inTime = $existing->punch_in;
                $outTime = $existing->punch_out;
            } elseif ($dayPunches->isNotEmpty()) {
                $firstIn = $dayPunches->firstWhere('type', 'in') ?? $dayPunches->first();
                $lastPunch = $dayPunches->last();
                $inTime = $firstIn?->punch_time?->format('H:i');
                $outTime = ($lastPunch && $lastPunch->type === 'out')
                    ? $lastPunch->punch_time?->format('H:i')
                    : null;
            } elseif ($existing && !in_array($existing->source, ['Mobile', 'Mobile app', 'Web'], true)) {
                $inTime = $existing->punch_in;
                $outTime = $existing->punch_out;
            }

            $eval = $this->evaluateDayStatus($emp, $dateStr, $inTime, $outTime);

            $rec = AttendanceRecord::updateOrCreate(
                ['employee_id' => $emp->id, 'date' => $dateStr],
                [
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
                    'source' => $existing?->source ?: 'Web',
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
                ]
            );

            $records[] = $rec;
        }

        return $records;
    }

    public function recordPunch(
        Employee $emp,
        string $type,
        ?string $timeStr = null,
        string $source = 'Web',
        ?float $lat = null,
        ?float $lng = null,
        ?string $ipAddress = null,
        ?string $dateStr = null,
        ?array $gpsMeta = null
    ): array {
        if ($emp->isAttendanceExempt()) {
            throw new Exception('Super Admin users are exempt from punch-in and punch-out requirements.');
        }

        $dateStr = $dateStr ?: Carbon::today()->format('Y-m-d');
        $nowTime = $timeStr ?: Carbon::now()->format('H:i');

        // Strong server-side GPS telemetry & anti-replay validation
        if ($lat !== null && $lng !== null) {
            if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 || (abs($lat) < 0.0001 && abs($lng) < 0.0001)) {
                throw new Exception("Punch {$type} blocked: Invalid GPS coordinates.");
            }
        }
        if (is_array($gpsMeta)) {
            if (isset($gpsMeta['accuracy']) && is_numeric($gpsMeta['accuracy'])) {
                $acc = (float) $gpsMeta['accuracy'];
                if ($acc <= 0) {
                    throw new Exception("Punch {$type} blocked: Invalid GPS accuracy.");
                }
                if ($emp->geo_enabled && AppSetting::get('geo_action_outside', 'block') === 'block' && $acc > 500) {
                    throw new Exception("Punch {$type} blocked: GPS signal is too inaccurate ({$acc}m). Please enable High Accuracy GPS and retry.");
                }
            }
            if (isset($gpsMeta['timestamp_ms']) && is_numeric($gpsMeta['timestamp_ms'])) {
                $driftMs = abs((int) round(microtime(true) * 1000) - (int) $gpsMeta['timestamp_ms']);
                if ($driftMs > 180000) {
                    throw new Exception("Punch {$type} blocked: Stale or replayed GPS fix. Please refresh your location and try again.");
                }
            }
        }

        $geoStatus = 'Inside fence';
        $outsideAction = AppSetting::get('geo_action_outside', 'block');

        if ($emp->geo_enabled) {
            if ($lat === null || $lng === null) {
                if ($outsideAction === 'block') {
                    throw new Exception("Live GPS location is required to punch {$type}. Please enable GPS / Location access on your device.");
                }
                $geoStatus = 'No GPS';
            } else {
                $geoCheck = $this->geoFenceService->evaluatePoint($lat, $lng);
                if (!$geoCheck['inside']) {
                    $fenceName = $geoCheck['fence'] ? $geoCheck['fence']->name : 'authorized office';
                    $fenceRadius = $geoCheck['fence'] ? $geoCheck['fence']->radius : 0;
                    throw new Exception("Punch {$type} blocked: You are {$geoCheck['distance']}m away from '{$fenceName}' (allowed range: {$fenceRadius}m).");
                }
            }
        } elseif (!$emp->geo_enabled) {
            $geoStatus = 'Fence off';
        }

        // Enforce alternating punch sequence:
        // Punch in is only available after punch out, and punch out is only available after punch in.
        $lastPunch = AttendancePunch::where('employee_id', $emp->id)
            ->whereDate('punch_time', $dateStr)
            ->orderBy('id', 'desc')
            ->first();

        $lastType = $lastPunch ? $lastPunch->type : null;

        if ($type === 'in') {
            if ($lastType === 'in') {
                throw new Exception("You are already punched in. Punch out is required before punching in again.");
            }
        } elseif ($type === 'out') {
            if ($lastType !== 'in') {
                throw new Exception("You cannot punch out without punching in first. Please punch in to start your shift.");
            }
        }

        $punchTimeCarbon = null;
        try {
            $punchTimeCarbon = Carbon::parse("{$dateStr} {$nowTime}");
        } catch (\Throwable $e) {
            $punchTimeCarbon = Carbon::now();
        }

        // Impossible travel / teleportation guard against previous punch on the same day
        if ($emp->geo_enabled && $lat !== null && $lng !== null && $lastPunch && $lastPunch->latitude !== null && $lastPunch->longitude !== null) {
            $jumpMeters = $this->geoFenceService->haversineDistance(
                (float) $lastPunch->latitude,
                (float) $lastPunch->longitude,
                $lat,
                $lng
            );
            $elapsedMins = max(1, abs($punchTimeCarbon->diffInMinutes($lastPunch->punch_time)));
            $speedKmh = ($jumpMeters / 1000.0) / ($elapsedMins / 60.0);
            if ($jumpMeters > 1000 && $speedKmh > 200) {
                throw new Exception("Punch {$type} blocked: Unrealistic location jump detected (suspected Fake GPS).");
            }
        }

        // Record punch log in AttendancePunch for complete audit tracking
        $newPunch = AttendancePunch::create([
            'employee_id' => $emp->id,
            'punch_time' => $punchTimeCarbon,
            'type' => $type,
            'source' => $source,
            'latitude' => $lat,
            'longitude' => $lng,
            'geo_status' => $geoStatus,
            'ip_address' => $ipAddress,
        ]);

        // Find or create today's record
        $rec = AttendanceRecord::firstOrNew([
            'employee_id' => $emp->id,
            'date' => $dateStr,
        ]);

        if ($type === 'in') {
            $rec->punch_in = $nowTime;
            $rec->punch_out = null;
        } else {
            $rec->punch_out = $nowTime;
        }

        $emp->source = $source;
        $emp->geo_status = $geoStatus;
        $emp->save();

        $eval = $this->evaluateDayStatus($emp, $dateStr, $rec->punch_in, $rec->punch_out);

        $rec->fill([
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
            'source' => $source,
            'geo_status' => $geoStatus,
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
        ]);
        $rec->save();

        $todayPunches = AttendancePunch::where('employee_id', $emp->id)
            ->whereDate('punch_time', $dateStr)
            ->orderBy('id', 'asc')
            ->get();

        return [
            'record' => $rec,
            'geo_status' => $geoStatus,
            'type' => $type,
            'time' => $nowTime,
            'last_punch_type' => $type,
            'can_punch_in' => ($type === 'out'),
            'can_punch_out' => ($type === 'in'),
            'today_punches' => $todayPunches,
        ];
    }

    public function calculateMonthlyAttendance(Employee $emp, string $monthStr): array
    {
        $this->reconcilePastMissedPunches();

        $parts = explode('-', $monthStr);
        $year = (int) $parts[0];
        $month = (int) ($parts[1] ?? 1);
        $startDate = Carbon::createFromDate($year, $month, 1)->startOfDay();
        $endDate = $startDate->copy()->endOfMonth()->startOfDay();
        $totalDays = $startDate->daysInMonth;

        $startStr = $startDate->format('Y-m-d');
        $endStr = $endDate->format('Y-m-d');
        $todayStr = Carbon::today()->format('Y-m-d');

        if ($todayStr >= $startStr && $todayStr <= $endStr) {
            $this->syncAttendanceForDate($todayStr, $emp->firm_id);
        }

        $firmName = $emp->firm ? $emp->firm->name : '';
        $joiningStr = $emp->joining_date ? Carbon::parse($emp->joining_date)->format('Y-m-d') : null;

        $recordsByDate = AttendanceRecord::where('employee_id', $emp->id)
            ->whereBetween('date', [$startStr, $endStr])
            ->get()
            ->keyBy(fn ($r) => $r->date instanceof Carbon ? $r->date->format('Y-m-d') : (string) $r->date);

        $holidaysByDate = Holiday::whereBetween('date', [$startStr, $endStr])
            ->get()
            ->groupBy(fn ($h) => $h->date instanceof Carbon ? $h->date->format('Y-m-d') : (string) $h->date);

        $weeklyOffDays = WeeklyOff::where('is_active', true)
            ->pluck('day_of_week')
            ->map(fn ($d) => (int) $d)
            ->all();

        $approvedLeaves = LeaveRequest::where('employee_id', $emp->id)
            ->where('status', 'Approved')
            ->whereDate('from_date', '<=', $endStr)
            ->whereDate('to_date', '>=', $startStr)
            ->get();

        $holidaysCount = 0;
        $weeklyOffCount = 0;
        $naDays = 0;
        $presentDays = 0;
        $absentDays = 0;
        $halfDays = 0;
        $missedPunchDays = 0;
        $paidLeaveDays = 0.0;
        $lwpDays = 0.0;
        $workedHours = 0.0;
        $lateMins = 0;
        $earlyMins = 0;
        $otMins = 0;

        for ($day = 1; $day <= $totalDays; $day++) {
            $dObj = Carbon::createFromDate($year, $month, $day);
            $curDate = $dObj->format('Y-m-d');
            $rec = $recordsByDate->get($curDate);

            // Pre-joining date: Not Applicable
            if ($joiningStr && $curDate < $joiningStr) {
                $naDays++;
                continue;
            }

            // 1. Holiday
            $matchedHoliday = $holidaysByDate->get($curDate, collect())
                ->first(fn ($h) => $h->applies_to === 'all' || $h->applies_to === $firmName);
            if ($matchedHoliday) {
                $holidaysCount++;
                continue;
            }

            // 2. Weekly Off
            if (in_array($dObj->dayOfWeek, $weeklyOffDays, true)) {
                $weeklyOffCount++;
                continue;
            }

            // 3. Approved Leave
            $matchedLeave = $approvedLeaves->first(function ($lv) use ($curDate) {
                $from = $lv->from_date instanceof Carbon ? $lv->from_date->format('Y-m-d') : (string) $lv->from_date;
                $to = $lv->to_date instanceof Carbon ? $lv->to_date->format('Y-m-d') : (string) $lv->to_date;
                return $curDate >= $from && $curDate <= $to;
            });
            if ($matchedLeave) {
                if ($rec) {
                    $lateMins += (int) ($rec->late_mins ?? 0);
                    $earlyMins += (int) ($rec->early_mins ?? 0);
                    $otMins += (int) ($rec->ot_mins ?? 0);
                    $workedHours += (float) ($rec->worked_hours ?? 0);
                }

                if ($matchedLeave->half_day) {
                    if ($matchedLeave->is_paid) {
                        // Paid half-day leave + half-day worked => full paid day, no LWP deduction
                        $paidLeaveDays += 0.5;
                        $presentDays += 0.5;
                    } else {
                        // Unpaid half-day leave => count explicitly once in lwp_days (never via halfDays penalty)
                        $lwpDays += 0.5;
                        $presentDays += 0.5;
                    }
                } else {
                    if ($matchedLeave->is_paid) {
                        $paidLeaveDays += 1.0;
                    } else {
                        $lwpDays += 1.0;
                    }
                }
                continue;
            }

            // 4. Future working day without scheduled Holiday/WO/Leave
            if ($curDate > $todayStr) {
                $naDays++;
                continue;
            }

            // 5. Past / Current working day evaluation (identical to Monthly Attendance Report)
            if ($rec) {
                $workedHours += (float) ($rec->worked_hours ?? 0);
                $lateMins += (int) ($rec->late_mins ?? 0);
                $earlyMins += (int) ($rec->early_mins ?? 0);
                $otMins += (int) ($rec->ot_mins ?? 0);

                if ($rec->is_msp || $rec->status === 'Missed punch') {
                    $missedPunchDays++;
                } elseif (
                    $rec->is_present
                    || ($rec->punch_in && $rec->punch_out && !$rec->is_on_leave)
                ) {
                    $presentDays++;
                } elseif ($rec->is_half_day) {
                    $halfDays++;
                } else {
                    $absentDays++;
                }
            } else {
                $absentDays++;
            }
        }

        $workingDays = max(0, $totalDays - $holidaysCount - $weeklyOffCount - $naDays);
        $daysWorked = max(0.0, round((float) $presentDays + ($halfDays * 0.5) + $paidLeaveDays, 2));

        return [
            'total_days' => $totalDays,
            'working_days' => $workingDays,
            'days_worked' => $daysWorked,
            'present_days' => $presentDays,
            'holidays_count' => $holidaysCount,
            'weekly_off_count' => $weeklyOffCount,
            'na_days' => $naDays,
            'paid_leave_days' => round($paidLeaveDays, 2),
            'lwp_days' => round($lwpDays, 2),
            'absent_days' => round((float) $absentDays, 2),
            'half_days' => $halfDays,
            'missed_punch_days' => $missedPunchDays,
            'worked_hours' => round($workedHours, 2),
            'late_mins' => $lateMins,
            'early_mins' => $earlyMins,
            'ot_mins' => $otMins,
        ];
    }
}
