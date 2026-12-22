<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\AttendanceRegularization;
use App\Models\PayrollAdhocAdjustment;
use App\Models\PayrollItem;
use App\Models\PayrollMonth;
use App\Models\SalaryComponent;
use App\Models\SalaryStructure;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PayrollService
{
    public const WORKING_MINUTES_PER_DAY = 540; // 9-hour working day (9 * 60)

    protected AttendanceService $attendanceService;

    public function __construct(AttendanceService $attendanceService)
    {
        $this->attendanceService = $attendanceService;
    }

    public function calculateMonthlyMinutes(int $daysInMonth, float $workingDays = 0.0, ?string $salaryMethod = null): int
    {
        $method = $salaryMethod ?: AppSetting::get('salary_calculation_method', 'calendar_month_minutes');
        if ($method === 'working_days_hours' && $workingDays > 0) {
            return max(1, (int) round($workingDays * self::WORKING_MINUTES_PER_DAY));
        }

        return max(1, $daysInMonth * self::WORKING_MINUTES_PER_DAY);
    }

    /**
     * Safely evaluate a mathematical formula string with a scope dictionary.
     */
    public function evaluateFormulaSafe(string $formulaStr, array $scope): float
    {
        $expr = trim($formulaStr);

        // Sort keys descending by length so longer variable names match first
        $keys = array_keys($scope);
        usort($keys, fn($a, $b) => strlen($b) - strlen($a));

        foreach ($keys as $k) {
            $val = $scope[$k];
            $pattern = '/\b' . preg_quote($k, '/') . '\b/';
            $expr = preg_replace($pattern, '(' . (float) $val . ')', $expr);
        }

        // Allow safe MIN/MAX functions and comparison operators for statutory slabs
        $checkExpr = preg_replace('/\b(?:MIN|MAX)\s*\(/i', '(', $expr);

        // Disallow single '=' assignment (allow <=, >=, ==)
        if (preg_match('/(?<![<>!])=(?!=)/', $checkExpr)) {
            throw new Exception("Formula contains unsupported assignment operator: {$formulaStr}");
        }

        // Strictly check allowed characters: digits, operators, parens, comma, comparisons, dot, spaces
        if (!preg_match('/^[0-9+\-*\/(),.<>=!\s]+$/', $checkExpr)) {
            throw new Exception("Formula contains invalid characters or unknown variable tokens: {$formulaStr}");
        }

        // Normalize MIN/MAX to lowercase PHP built-ins
        $expr = preg_replace('/\bMIN\s*\(/i', 'min(', $expr);
        $expr = preg_replace('/\bMAX\s*\(/i', 'max(', $expr);

        // Evaluate using safe arithmetic evaluation
        try {
            $calc = @eval("return ({$expr});");
            if (is_bool($calc)) {
                return $calc ? 1.0 : 0.0;
            }
            if (!is_numeric($calc) || is_nan($calc) || is_infinite($calc)) {
                throw new Exception("Formula did not evaluate to a valid finite number: {$formulaStr}");
            }
            return (float) $calc;
        } catch (\Throwable $e) {
            throw new Exception("Syntax error in formula structure: {$formulaStr}");
        }
    }

    public function getMonthState(string $monthStr): PayrollMonth
    {
        return PayrollMonth::firstOrCreate(
            ['month' => $monthStr],
            [
                'attendance_submitted' => false,
                'payroll_run' => false,
                'finalized' => false,
                'locked' => false,
            ]
        );
    }

    /**
     * Calculate non-monetary attendance metrics (OT & deduction minutes, worked/LWP days)
     * for previewing and locking monthly attendance before payroll run.
     */
    public function calculateAttendancePreview(string $monthStr, ?array $firmIds = null, ?array $employeeIds = null): array
    {
        $query = Employee::attendanceEligible()->with(['firm', 'shift']);
        if (!empty($firmIds)) {
            $query->whereIn('firm_id', array_map('intval', $firmIds));
        }
        if (!empty($employeeIds)) {
            $query->whereIn('id', array_map('intval', $employeeIds));
        }

        $employees = $query->orderBy('emp_code')->get();
        $rows = [];

        foreach ($employees as $emp) {
            $att = $this->attendanceService->calculateMonthlyAttendance($emp, $monthStr);
            $shift = $this->attendanceService->getEffectiveShift($emp);

            $lateMins = (int) ($att['late_mins'] ?? 0);
            $earlyMins = (int) ($att['early_mins'] ?? 0);
            $otMins = (int) ($att['ot_mins'] ?? 0);

            $rows[] = [
                'employee_id' => $emp->id,
                'emp_code' => $emp->emp_code,
                'name' => $emp->name,
                'designation' => $emp->designation,
                'department' => $emp->department,
                'firm_id' => $emp->firm_id,
                'firm_name' => $emp->firm?->name ?? '—',
                'shift_name' => $shift?->name ?? 'Default Shift',
                'shift_timing' => $shift ? ($shift->start_time . '–' . $shift->end_time) : '—',
                'total_days' => (int) ($att['total_days'] ?? 0),
                'working_days' => (int) ($att['working_days'] ?? 0),
                'days_worked' => (float) ($att['days_worked'] ?? 0),
                'present_days' => (float) ($att['present_days'] ?? 0),
                'holidays_count' => (int) ($att['holidays_count'] ?? 0),
                'weekly_off_count' => (int) ($att['weekly_off_count'] ?? 0),
                'lwp_days' => (float) ($att['lwp_days'] ?? 0),
                'absent_days' => (float) ($att['absent_days'] ?? 0),
                'half_days' => (float) ($att['half_days'] ?? 0),
                'missed_punch_days' => (int) ($att['missed_punch_days'] ?? 0),
                'late_mins' => $lateMins,
                'early_mins' => $earlyMins,
                'deduction_mins' => $lateMins + $earlyMins,
                'ot_mins' => $otMins,
            ];
        }

        return $rows;
    }

    /**
     * Compute an employee's applied statutory Salary Structure breakdown (without month-specific penalties).
     */
    public function getEmployeeStructuredBreakdown(Employee $emp): array
    {
        SalaryStructure::ensureDefaults();

        $baseSalary = (float) ($emp->salary ?? 0);

        if ($emp->salary_structure_disabled) {
            return [
                'mode' => 'disabled',
                'structure' => [
                    'id' => null,
                    'code' => 'DISABLED',
                    'name' => 'Salary Structure Disabled (Flat Base)',
                    'description' => 'Statutory salary structure is disabled for this employee. Flat base salary applies with attendance OT/deductions only.',
                    'is_default' => false,
                    'is_statutory' => false,
                    'rules' => [
                        'Statutory structure disabled for this employee',
                        'No EPF, ESIC, HRA split, or Professional Tax applied',
                    ],
                ],
                'base_salary' => round($baseSalary, 2),
                'earnings' => [
                    [
                        'name' => 'Consolidated Base Salary',
                        'formula' => 'BASE',
                        'rule_note' => 'Flat Base (Structure Disabled)',
                        'amount' => round($baseSalary, 2),
                    ],
                ],
                'deductions' => [],
                'gross_earnings' => round($baseSalary, 2),
                'total_deductions' => 0.0,
                'net_salary' => round($baseSalary, 2),
            ];
        }

        $isCustom = !empty($emp->custom_salary_structure['components']) && is_array($emp->custom_salary_structure['components']);
        if ($isCustom) {
            $components = $emp->custom_salary_structure['components'];
            $structureMeta = [
                'id' => null,
                'code' => 'CUSTOM',
                'name' => $emp->custom_salary_structure['name'] ?? 'Custom Employee Structure',
                'description' => 'Custom salary structure configured for this employee.',
                'is_default' => false,
                'is_statutory' => false,
                'rules' => $emp->custom_salary_structure['rules'] ?? ['Custom employee-specific salary rules'],
            ];
        } else {
            $structure = $emp->salaryStructure
                ?: SalaryStructure::where('is_default', true)->first()
                ?: SalaryStructure::first();
            $components = $structure ? ($structure->components ?? []) : [];
            $structureMeta = $structure ? [
                'id' => $structure->id,
                'code' => $structure->code,
                'name' => $structure->name,
                'description' => $structure->description,
                'is_default' => $structure->is_default,
                'is_statutory' => $structure->is_statutory,
                'rules' => $structure->rules ?? [],
            ] : null;
        }

        $totalDays = 30.0;
        $totalMonthMins = $this->calculateMonthlyMinutes((int) $totalDays, 26.0);
        $perMin = $baseSalary > 0 ? ($baseSalary / $totalMonthMins) : 0.0;
        $otMultiplier = (float) AppSetting::get('overtime_multiplier', 1.0);

        $scope = [
            'BASE' => $baseSalary,
            'TOTAL_DAYS' => $totalDays,
            'CALENDAR_DAYS' => $totalDays,
            'TOTAL_MONTH_MINS' => $totalMonthMins,
            'PER_MINUTE_RATE' => $perMin,
            'PER_MINUTE_SALARY' => $perMin,
            'OT_MULTIPLIER' => $otMultiplier,
            'WORKING_DAYS' => 26.0,
            'WORKED_DAYS' => 26.0,
            'LWP_DAYS' => 0.0,
            'ABSENT_DAYS' => 0.0,
            'HALF_DAYS' => 0.0,
            'LATE_MINS' => 0.0,
            'EARLY_MINS' => 0.0,
            'OT_MINS' => 0.0,
            'SHIFT_MINS' => 540.0,
            'GROSS' => $baseSalary,
        ];

        $compValues = [];
        $earnings = [];
        $deductions = [];
        $grossEarnings = 0.0;
        $totalDeductions = 0.0;

        foreach ($components as $comp) {
            $name = $comp['name'] ?? '';
            $type = $comp['type'] ?? 'earning';
            $formula = $comp['formula'] ?? '0';
            $ruleNote = $comp['rule_note'] ?? null;
            $varName = strtoupper(preg_replace('/\s+/', '_', trim($name)));

            try {
                $val = $this->evaluateFormulaSafe($formula, array_merge($scope, $compValues));
            } catch (\Throwable $e) {
                $val = 0.0;
            }
            $val = round(max(0.0, $val), 2);
            $compValues[$varName] = $val;

            $entry = [
                'name' => $name,
                'formula' => $formula,
                'rule_note' => $ruleNote,
                'amount' => $val,
            ];

            if ($type === 'earning') {
                $earnings[] = $entry;
                $grossEarnings += $val;
                $scope['GROSS'] = $grossEarnings;
            } else {
                $deductions[] = $entry;
                $totalDeductions += $val;
            }
        }

        return [
            'mode' => $isCustom ? 'custom' : 'preset',
            'structure' => $structureMeta,
            'base_salary' => round($baseSalary, 2),
            'earnings' => $earnings,
            'deductions' => $deductions,
            'gross_earnings' => round($grossEarnings, 2),
            'total_deductions' => round($totalDeductions, 2),
            'net_salary' => round(max(0.0, $grossEarnings - $totalDeductions), 2),
        ];
    }

    public function calculateSalaryMaster(string $monthStr, ?string $firmName = null, ?array $onlyEmployeeIds = null): array
    {
        SalaryStructure::ensureDefaults();

        $query = Employee::active()->with(['firm', 'policy', 'shift', 'salaryStructure']);
        if ($firmName && $firmName !== 'all') {
            $query->whereHas('firm', fn($q) => $q->where('name', $firmName));
        }
        if ($onlyEmployeeIds !== null) {
            if (empty($onlyEmployeeIds)) {
                return [];
            }
            $query->whereIn('id', array_map('intval', $onlyEmployeeIds));
        }

        $employees = $query->get();
        $globalComponents = SalaryComponent::where('is_active', true)->orderBy('order_index')->get();
        $defaultStructure = SalaryStructure::where('is_default', true)->first() ?: SalaryStructure::first();
        $results = [];

        $daysInMonth = Carbon::createFromFormat('Y-m', $monthStr)->daysInMonth;
        $otMultiplier = (float) AppSetting::get('overtime_multiplier', 1.0);
        $salaryMethod = AppSetting::get('salary_calculation_method', 'calendar_month_minutes');
        $adhocByEmp = Schema::hasTable('payroll_adhoc_adjustments')
            ? PayrollAdhocAdjustment::where('month', $monthStr)
                ->when(
                    Schema::hasColumn('payroll_adhoc_adjustments', 'status'),
                    fn ($q) => $q->where(fn ($sq) => $sq->whereNull('status')->orWhere('status', 'approved'))
                )
                ->orderBy('id')
                ->get()
                ->groupBy('employee_id')
            : collect();

        foreach ($employees as $emp) {
            $att = $this->attendanceService->calculateMonthlyAttendance($emp, $monthStr);
            $shift = $this->attendanceService->getEffectiveShift($emp);
            $shiftMins = max(1, $this->attendanceService->timeToMins($shift->end_time) - $this->attendanceService->timeToMins($shift->start_time));

            // 9-hour working day minutes formula (540 mins/day)
            $totalMonthlyMinutes = $this->calculateMonthlyMinutes(
                $daysInMonth,
                (float) ($att['working_days'] ?? 0),
                $salaryMethod
            );
            $perMinuteSalary = ($emp->salary > 0 && $totalMonthlyMinutes > 0)
                ? ($emp->salary / $totalMonthlyMinutes)
                : 0.0;

            $calcLateDeduction = round($att['late_mins'] * $perMinuteSalary, 2);
            $calcEarlyDeduction = round($att['early_mins'] * $perMinuteSalary, 2);
            $calcOtPay = round($att['ot_mins'] * $perMinuteSalary * $otMultiplier, 2);

            $scope = [
                'BASE' => (float) $emp->salary,
                'TOTAL_DAYS' => (float) $daysInMonth,
                'CALENDAR_DAYS' => (float) $daysInMonth,
                'TOTAL_MONTH_MINS' => (float) $totalMonthlyMinutes,
                'PER_MINUTE_RATE' => (float) $perMinuteSalary,
                'PER_MINUTE_SALARY' => (float) $perMinuteSalary,
                'OT_MULTIPLIER' => (float) $otMultiplier,
                'WORKING_DAYS' => (float) $att['working_days'],
                'WORKED_DAYS' => (float) $att['days_worked'],
                'LWP_DAYS' => (float) $att['lwp_days'],
                'ABSENT_DAYS' => (float) $att['absent_days'] + ((float) ($att['missed_punch_days'] ?? 0)),
                'HALF_DAYS' => (float) $att['half_days'],
                'LATE_MINS' => (float) $att['late_mins'],
                'EARLY_MINS' => (float) $att['early_mins'],
                'OT_MINS' => (float) $att['ot_mins'],
                'SHIFT_MINS' => (float) $shiftMins,
                'GROSS' => (float) $emp->salary,
            ];

            $compValues = [];
            $grossEarnings = 0.0;
            $totalDeductions = 0.0;

            $effectiveStructure = $emp->salaryStructure ?: $defaultStructure;
            $structureMeta = $effectiveStructure ? [
                'id' => $effectiveStructure->id,
                'code' => $effectiveStructure->code,
                'name' => $effectiveStructure->name,
            ] : null;

            if ($emp->salary_structure_disabled) {
                $structureMeta = ['id' => null, 'code' => 'DISABLED', 'name' => 'Disabled (Flat Base)'];
                $componentsToEval = [
                    ['name' => 'Consolidated Base', 'type' => 'earning', 'formula' => 'BASE'],
                    ['name' => 'Overtime pay', 'type' => 'earning', 'formula' => 'OT_MINS*PER_MINUTE_SALARY*OT_MULTIPLIER'],
                    ['name' => 'Late deduction', 'type' => 'deduction', 'formula' => 'LATE_MINS*PER_MINUTE_SALARY'],
                    ['name' => 'Early going deduction', 'type' => 'deduction', 'formula' => 'EARLY_MINS*PER_MINUTE_SALARY'],
                    ['name' => 'Unpaid leave and absence', 'type' => 'deduction', 'formula' => '(LWP_DAYS+ABSENT_DAYS)*(BASE/TOTAL_DAYS)'],
                ];
            } elseif (!empty($emp->custom_salary_structure['components']) && is_array($emp->custom_salary_structure['components'])) {
                $structureMeta = [
                    'id' => null,
                    'code' => 'CUSTOM',
                    'name' => $emp->custom_salary_structure['name'] ?? 'Custom Structure',
                ];
                $componentsToEval = $emp->custom_salary_structure['components'];
            } elseif ($emp->salaryStructure && !empty($emp->salaryStructure->components)) {
                $componentsToEval = $emp->salaryStructure->components;
            } elseif ($globalComponents->isNotEmpty()) {
                $componentsToEval = $globalComponents;
            } else {
                $componentsToEval = $defaultStructure?->components ?? [];
            }

            foreach ($componentsToEval as $comp) {
                $compName = is_array($comp) ? ($comp['name'] ?? '') : $comp->name;
                $compFormula = is_array($comp) ? ($comp['formula'] ?? '0') : $comp->formula;
                $compType = is_array($comp) ? ($comp['type'] ?? 'earning') : $comp->type;
                $varName = strtoupper(preg_replace('/\s+/', '_', trim($compName)));

                try {
                    $currentScope = array_merge($scope, $compValues);
                    $val = $this->evaluateFormulaSafe($compFormula, $currentScope);
                    $compValues[$varName] = $val;

                    if ($compType === 'earning') {
                        $grossEarnings += $val;
                        $scope['GROSS'] = $grossEarnings;
                    } else {
                        $totalDeductions += $val;
                    }
                } catch (\Throwable $e) {
                    $compValues[$varName] = 0.0;
                }
            }

            // Apply dynamic per-minute attendance rates (9-hour working day = 540 mins/day)
            if (in_array($salaryMethod, ['calendar_month_minutes', 'working_days_hours'], true)) {
                if (array_key_exists('LATE_DEDUCTION', $compValues)) {
                    $compValues['LATE_DEDUCTION'] = $calcLateDeduction;
                }
                if (array_key_exists('EARLY_GOING_DEDUCTION', $compValues)) {
                    $compValues['EARLY_GOING_DEDUCTION'] = $calcEarlyDeduction;
                }
                if (array_key_exists('OVERTIME_PAY', $compValues)) {
                    $compValues['OVERTIME_PAY'] = $calcOtPay;
                }

                $grossEarnings = 0.0;
                $totalDeductions = 0.0;
                foreach ($componentsToEval as $comp) {
                    $compName = is_array($comp) ? ($comp['name'] ?? '') : $comp->name;
                    $compType = is_array($comp) ? ($comp['type'] ?? 'earning') : $comp->type;
                    $varName = strtoupper(preg_replace('/\s+/', '_', trim($compName)));
                    $val = $compValues[$varName] ?? 0.0;
                    if ($compType === 'earning') {
                        $grossEarnings += $val;
                    } else {
                        $totalDeductions += $val;
                    }
                }
            }

            $empAdhoc = $adhocByEmp->get($emp->id, collect());
            $adhocAdditions = round((float) $empAdhoc->where('type', 'addition')->sum('amount'), 2);
            $adhocDeductions = round((float) $empAdhoc->where('type', 'deduction')->sum('amount'), 2);
            $adhocItems = $empAdhoc->map(fn ($a) => [
                'id' => $a->id,
                'type' => $a->type,
                'reason' => $a->reason,
                'amount' => round((float) $a->amount, 2),
                'notes' => $a->notes,
            ])->values()->all();

            $grossEarnings += $adhocAdditions;
            $totalDeductions += $adhocDeductions;
            $compValues['ADHOC_ADDITIONS'] = $adhocAdditions;
            $compValues['ADHOC_DEDUCTIONS'] = $adhocDeductions;
            $compValues['ADHOC_ITEMS'] = $adhocItems;

            $netPayable = max(0.0, $grossEarnings - $totalDeductions);

            $lateDed = round($compValues['LATE_DEDUCTION'] ?? $calcLateDeduction, 2);
            $earlyDed = round($compValues['EARLY_GOING_DEDUCTION'] ?? $calcEarlyDeduction, 2);
            $otEarn = round($compValues['OVERTIME_PAY'] ?? $calcOtPay, 2);
            $otherDed = round(max(0.0, $totalDeductions - $lateDed - $earlyDed), 2);

            $results[] = [
                'employee' => $emp,
                'shift' => $shift,
                'salary_structure' => $structureMeta,
                'attendance' => $att,
                'scope' => $scope,
                'component_values' => $compValues,
                'calendar_days' => $daysInMonth,
                'total_monthly_minutes' => $totalMonthlyMinutes,
                'per_minute_salary' => round($perMinuteSalary, 4),
                'ot_multiplier' => $otMultiplier,
                'gross_earnings' => round($grossEarnings, 2),
                'total_deductions' => round($totalDeductions, 2),
                'net_payable' => round($netPayable, 2),
                'late_deduction' => $lateDed,
                'early_deduction' => $earlyDed,
                'ot_pay' => $otEarn,
                'other_deductions' => $otherDed,
                'adhoc_additions' => $adhocAdditions,
                'adhoc_deductions' => $adhocDeductions,
                'adhoc_items' => $adhocItems,
            ];
        }

        return $results;
    }

    /**
     * Read persisted PayrollItem rows for a month without overwriting historical calculations.
     */
    public function getPersistedSalaryRows(string $monthStr, ?string $firmName = null, ?array $onlyEmployeeIds = null): array
    {
        $mState = PayrollMonth::where('month', $monthStr)->first();
        if (!$mState) {
            return [];
        }

        $query = PayrollItem::with(['employee.firm', 'employee.policy', 'employee.shift', 'employee.salaryStructure'])
            ->where('payroll_month_id', $mState->id);

        if ($firmName && $firmName !== 'all') {
            $query->whereHas('employee.firm', fn ($q) => $q->where('name', $firmName));
        }
        if ($onlyEmployeeIds !== null) {
            if (empty($onlyEmployeeIds)) {
                return [];
            }
            $query->whereIn('employee_id', array_map('intval', $onlyEmployeeIds));
        }

        $items = $query->get();
        if ($items->isEmpty()) {
            return [];
        }

        $daysInMonth = Carbon::createFromFormat('Y-m', $monthStr)->daysInMonth;
        $salaryMethod = AppSetting::get('salary_calculation_method', 'calendar_month_minutes');
        $otMultiplier = (float) AppSetting::get('overtime_multiplier', 1.0);
        $defaultStructure = SalaryStructure::where('is_default', true)->first() ?: SalaryStructure::first();
        $adhocByEmp = Schema::hasTable('payroll_adhoc_adjustments')
            ? PayrollAdhocAdjustment::where('month', $monthStr)
                ->when(
                    Schema::hasColumn('payroll_adhoc_adjustments', 'status'),
                    fn ($q) => $q->where(fn ($sq) => $sq->whereNull('status')->orWhere('status', 'approved'))
                )
                ->orderBy('id')
                ->get()
                ->groupBy('employee_id')
            : collect();

        $results = [];
        foreach ($items as $item) {
            $emp = $item->employee;
            if (!$emp) {
                continue;
            }
            $shift = $this->attendanceService->getEffectiveShift($emp, "{$monthStr}-01");
            $compValues = is_array($item->component_values) ? $item->component_values : [];
            $adhocItems = $compValues['ADHOC_ITEMS'] ?? $adhocByEmp->get($emp->id, collect())->map(fn ($a) => [
                'id' => $a->id,
                'type' => $a->type,
                'reason' => $a->reason,
                'amount' => round((float) $a->amount, 2),
                'notes' => $a->notes,
            ])->values()->all();

            $totalMonthlyMinutes = $this->calculateMonthlyMinutes(
                $daysInMonth,
                (float) ($item->working_days ?? 0),
                $salaryMethod
            );
            $perMinuteSalary = $emp->salary > 0 && $totalMonthlyMinutes > 0
                ? ($emp->salary / $totalMonthlyMinutes)
                : 0.0;

            $effectiveStructure = $emp->salaryStructure ?: $defaultStructure;
            $structureMeta = $emp->salary_structure_disabled
                ? ['id' => null, 'code' => 'DISABLED', 'name' => 'Disabled (Flat Base)']
                : (!empty($emp->custom_salary_structure['components'])
                    ? ['id' => null, 'code' => 'CUSTOM', 'name' => $emp->custom_salary_structure['name'] ?? 'Custom Structure']
                    : ($effectiveStructure ? ['id' => $effectiveStructure->id, 'code' => $effectiveStructure->code, 'name' => $effectiveStructure->name] : null));

            $results[] = [
                'id' => $item->id,
                'employee' => $emp,
                'shift' => $shift,
                'salary_structure' => $structureMeta,
                'attendance' => [
                    'total_days' => (int) $item->total_days,
                    'working_days' => (int) $item->working_days,
                    'days_worked' => (float) $item->days_worked,
                    'holidays_count' => (int) $item->holidays_count,
                    'weekly_off_count' => (int) $item->weekly_off_count,
                    'lwp_days' => (float) $item->lwp_days,
                    'absent_days' => (float) $item->absent_days,
                    'half_days' => (int) $item->half_days,
                    'late_mins' => (int) $item->late_mins,
                    'early_mins' => (int) $item->early_mins,
                    'ot_mins' => (int) $item->ot_mins,
                ],
                'component_values' => $compValues,
                'calendar_days' => $daysInMonth,
                'total_monthly_minutes' => $totalMonthlyMinutes,
                'per_minute_salary' => round($perMinuteSalary, 4),
                'ot_multiplier' => $otMultiplier,
                'gross_earnings' => round((float) $item->gross_earnings, 2),
                'total_deductions' => round((float) $item->total_deductions, 2),
                'net_payable' => round((float) $item->net_payable, 2),
                'late_deduction' => round((float) $item->late_deduction, 2),
                'early_deduction' => round((float) $item->early_deduction, 2),
                'ot_pay' => round((float) $item->ot_pay, 2),
                'other_deductions' => round((float) $item->other_deductions, 2),
                'adhoc_additions' => round((float) ($compValues['ADHOC_ADDITIONS'] ?? 0), 2),
                'adhoc_deductions' => round((float) ($compValues['ADHOC_DEDUCTIONS'] ?? 0), 2),
                'adhoc_items' => $adhocItems,
                'recalculation_history' => $compValues['_RECALCULATION_HISTORY'] ?? [],
            ];
        }

        return $results;
    }

    public function getEmployeeSalarySummary(int $employeeId, string $monthStr): array
    {
        $all = $this->calculateSalaryMaster($monthStr);
        foreach ($all as $item) {
            if ($item['employee']->id === $employeeId) {
                return $item;
            }
        }
        $emp = Employee::with(['firm', 'policy', 'shift'])->findOrFail($employeeId);
        $daysInMonth = Carbon::createFromFormat('Y-m', $monthStr)->daysInMonth;
        $att = $this->attendanceService->calculateMonthlyAttendance($emp, $monthStr);
        $totalMonthlyMinutes = $this->calculateMonthlyMinutes($daysInMonth, (float) ($att['working_days'] ?? 0));
        $perMinuteSalary = $emp->salary > 0 ? ($emp->salary / $totalMonthlyMinutes) : 0.0;
        return [
            'employee' => $emp,
            'calendar_days' => $daysInMonth,
            'total_monthly_minutes' => $totalMonthlyMinutes,
            'per_minute_salary' => round($perMinuteSalary, 4),
            'ot_multiplier' => (float) AppSetting::get('overtime_multiplier', 1.0),
            'late_deduction' => 0.0,
            'early_deduction' => 0.0,
            'ot_pay' => 0.0,
            'gross_earnings' => $emp->salary,
            'total_deductions' => 0.0,
            'net_payable' => $emp->salary,
            'attendance' => $att,
        ];
    }

    public function saveAttendanceDraft(string $monthStr, array $firmIds = [], array $employeeIds = []): PayrollMonth
    {
        $mState = $this->getMonthState($monthStr);
        if ($mState->locked) {
            throw new Exception("Payroll month {$monthStr} is finalized and locked.");
        }
        if ($mState->attendance_submitted) {
            throw new Exception("Attendance for {$monthStr} has already been submitted. Attendance can only be submitted once per month.");
        }

        $previewRows = $this->calculateAttendancePreview(
            $monthStr,
            !empty($firmIds) ? $firmIds : null,
            !empty($employeeIds) ? $employeeIds : null
        );
        $resolvedEmpIds = array_values(array_map('intval', array_column($previewRows, 'employee_id')));
        if (empty($resolvedEmpIds)) {
            throw new Exception("Please select at least one employee to save attendance.");
        }

        $mState->submitted_firm_ids = array_values(array_map('intval', $firmIds));
        $mState->submitted_employee_ids = $resolvedEmpIds;
        $mState->attendance_preview_rows = $previewRows;
        $mState->attendance_saved = true;
        $mState->attendance_submitted = false;
        $mState->save();

        return $mState;
    }

    public function submitAttendance(string $monthStr, array $firmIds = [], array $employeeIds = []): PayrollMonth
    {
        $mState = $this->getMonthState($monthStr);
        if ($mState->locked) {
            throw new Exception("Payroll month {$monthStr} is finalized and locked.");
        }
        if ($mState->attendance_submitted) {
            throw new Exception("Attendance for {$monthStr} has already been submitted. Attendance can only be submitted once per month.");
        }

        if (empty($employeeIds) && $mState->attendance_saved && !empty($mState->submitted_employee_ids)) {
            $firmIds = $mState->submitted_firm_ids ?? [];
            $employeeIds = $mState->submitted_employee_ids ?? [];
        }

        $previewRows = $this->calculateAttendancePreview(
            $monthStr,
            !empty($firmIds) ? $firmIds : null,
            !empty($employeeIds) ? $employeeIds : null
        );

        $resolvedEmpIds = array_values(array_map('intval', array_column($previewRows, 'employee_id')));
        if (empty($resolvedEmpIds)) {
            throw new Exception("Please select at least one employee to submit attendance.");
        }

        $mState->submitted_firm_ids = array_values(array_map('intval', $firmIds));
        $mState->submitted_employee_ids = $resolvedEmpIds;
        $mState->attendance_preview_rows = $previewRows;
        $mState->attendance_saved = true;
        $mState->attendance_submitted = true;
        $mState->attendance_submitted_at = now();
        $mState->save();

        return $mState;
    }

    public function executePayrollRun(string $monthStr): array
    {
        $mState = $this->getMonthState($monthStr);
        if ($mState->locked) {
            throw new Exception("Payroll month {$monthStr} is finalized and locked.");
        }

        $onlyEmployeeIds = (!empty($mState->submitted_employee_ids) && is_array($mState->submitted_employee_ids))
            ? $mState->submitted_employee_ids
            : null;

        $salaryRows = $this->calculateSalaryMaster($monthStr, null, $onlyEmployeeIds);

        DB::transaction(function () use ($mState, $salaryRows) {
            PayrollItem::where('payroll_month_id', $mState->id)->delete();

            foreach ($salaryRows as $row) {
                $emp = $row['employee'];
                $att = $row['attendance'];

                PayrollItem::create([
                    'payroll_month_id' => $mState->id,
                    'employee_id' => $emp->id,
                    'base_salary' => $emp->salary,
                    'total_days' => $att['total_days'],
                    'working_days' => $att['working_days'],
                    'days_worked' => $att['days_worked'],
                    'holidays_count' => $att['holidays_count'],
                    'weekly_off_count' => $att['weekly_off_count'],
                    'lwp_days' => $att['lwp_days'],
                    'absent_days' => $att['absent_days'],
                    'half_days' => $att['half_days'],
                    'late_mins' => $att['late_mins'],
                    'late_deduction' => $row['late_deduction'],
                    'early_mins' => $att['early_mins'],
                    'early_deduction' => $row['early_deduction'],
                    'ot_mins' => $att['ot_mins'],
                    'ot_pay' => $row['ot_pay'],
                    'gross_earnings' => $row['gross_earnings'],
                    'other_deductions' => $row['other_deductions'],
                    'total_deductions' => $row['total_deductions'],
                    'net_payable' => $row['net_payable'],
                    'component_values' => $row['component_values'],
                ]);
            }

            $mState->payroll_run = true;
            $mState->payroll_run_at = now();
            $mState->save();
        });

        return [
            'month_state' => $mState,
            'items_count' => count($salaryRows),
            'total_net_payable' => array_sum(array_column($salaryRows, 'net_payable')),
        ];
    }

    public function reopenAttendance(string $monthStr): PayrollMonth
    {
        $mState = $this->getMonthState($monthStr);
        if ($mState->locked) {
            throw new Exception("Month {$monthStr} is finalized and locked. Reopen the month first before reopening submitted attendance.");
        }

        DB::transaction(function () use ($mState) {
            PayrollItem::where('payroll_month_id', $mState->id)->delete();
            $mState->attendance_submitted = false;
            $mState->attendance_submitted_at = null;
            $mState->payroll_run = false;
            $mState->payroll_run_at = null;
            $mState->attendance_saved = !empty($mState->submitted_employee_ids);
            $mState->save();
        });

        return $mState->fresh();
    }

    public function includeAllActiveEmployees(string $monthStr): PayrollMonth
    {
        $mState = $this->getMonthState($monthStr);
        if ($mState->locked) {
            throw new Exception("Month {$monthStr} is finalized and locked. Reopen the month first.");
        }

        $allFirmIds = \App\Models\Firm::pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        $allEmpIds = Employee::attendanceEligible()->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

        $previewRows = $this->calculateAttendancePreview($monthStr, $allFirmIds ?: null, $allEmpIds ?: null);
        $resolvedEmpIds = array_values(array_map('intval', array_column($previewRows, 'employee_id')));

        if (empty($resolvedEmpIds)) {
            throw new Exception("No active attendance-eligible employees found for {$monthStr}.");
        }

        DB::transaction(function () use ($mState, $allFirmIds, $resolvedEmpIds, $previewRows) {
            PayrollItem::where('payroll_month_id', $mState->id)->delete();
            $mState->submitted_firm_ids = $allFirmIds;
            $mState->submitted_employee_ids = $resolvedEmpIds;
            $mState->attendance_preview_rows = $previewRows;
            $mState->attendance_saved = true;
            // Clear stale payroll run totals if attendance scope expanded so admin runs payroll with all staff
            $mState->payroll_run = false;
            $mState->payroll_run_at = null;
            if (!$mState->attendance_submitted) {
                $mState->attendance_submitted = false;
            }
            $mState->save();
        });

        return $mState->fresh();
    }

    public function finalizeMonth(string $monthStr): PayrollMonth
    {
        $mState = $this->getMonthState($monthStr);
        if ($mState->locked) {
            throw new Exception("Month {$monthStr} is already finalized.");
        }
        if (!$mState->payroll_run) {
            // Auto run if not yet run
            $this->executePayrollRun($monthStr);
        }

        $mState->finalized = true;
        $mState->locked = true;
        $mState->finalized_at = now();
        $mState->save();

        return $mState;
    }

    public function reopenMonth(string $monthStr): PayrollMonth
    {
        $mState = $this->getMonthState($monthStr);
        $mState->finalized = false;
        $mState->locked = false;
        $mState->save();

        return $mState;
    }

    public function checkPendingApprovalsInMonth(string $monthStr, ?string $firmName = null): array
    {
        $empQuery = Employee::attendanceEligible();
        if ($firmName && $firmName !== 'all') {
            $empQuery->whereHas('firm', fn($q) => $q->where('name', $firmName));
        }
        $empIds = $empQuery->pluck('id');

        $pendingLeaves = LeaveRequest::where('status', 'Pending')
            ->whereIn('employee_id', $empIds)
            ->where(function ($q) use ($monthStr) {
                $q->where('from_date', 'like', "{$monthStr}%")
                  ->orWhere('to_date', 'like', "{$monthStr}%");
            })
            ->with('employee')
            ->get();

        $pendingAr = AttendanceRegularization::where('status', 'Pending')
            ->whereIn('employee_id', $empIds)
            ->where('date', 'like', "{$monthStr}%")
            ->with('employee')
            ->get();

        return [
            'leaves' => $pendingLeaves,
            'regularizations' => $pendingAr,
            'total' => $pendingLeaves->count() + $pendingAr->count(),
        ];
    }
}
