<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\PayrollAdhocAdjustment;
use App\Models\PayrollItem;
use App\Models\PayrollMonth;
use App\Models\PayrollRecalculationLog;
use App\Models\Policy;
use App\Models\PolicyAssignment;
use App\Models\PolicyVersion;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PolicyVersioningService
{
    public function __construct(
        protected AttendanceService $attendanceService,
        protected PayrollService $payrollService,
        protected AuditService $auditService,
        protected NotificationService $notificationService
    ) {}

    /**
     * Ensure an employee has a baseline PolicyAssignment prior to $beforeDate
     * referencing their existing Policy / PolicyVersion so dates prior to a
     * new policy effective date continue resolving the old policy values.
     */
    protected function ensureBaselineAssignment(Employee $emp, string $beforeDate, ?PolicyVersion $overridePrevVersion = null, ?int $actorId = null): void
    {
        if (!Schema::hasTable('policy_assignments') || !Schema::hasTable('policy_versions')) {
            return;
        }

        $hasEarlier = PolicyAssignment::where('employee_id', $emp->id)
            ->whereDate('effective_from', '<', $beforeDate)
            ->exists();

        if ($hasEarlier) {
            return;
        }

        $prevPolicy = $emp->policy_id ? Policy::find($emp->policy_id) : null;
        if (!$prevPolicy && !$overridePrevVersion) {
            return;
        }

        $version = $overridePrevVersion;
        if (!$version && $prevPolicy) {
            $version = PolicyVersion::where('policy_id', $prevPolicy->id)
                ->orderBy('version_number', 'asc')
                ->first();

            if (!$version) {
                $version = $this->createSnapshotVersion($prevPolicy, [
                    'name' => $prevPolicy->name,
                    'shift_id' => $prevPolicy->shift_id,
                    'late_grace' => $prevPolicy->late_grace,
                    'early_grace' => $prevPolicy->early_grace,
                    'half_day_hours' => $prevPolicy->half_day_hours,
                    'full_day_hours' => $prevPolicy->full_day_hours,
                    'ot_grace' => $prevPolicy->ot_grace,
                    'min_ot_mins' => $prevPolicy->min_ot_mins,
                ], 'all', '2020-01-01', [], $actorId, 'Baseline snapshot before policy change');
            }
        }

        if ($version) {
            PolicyAssignment::create([
                'policy_id' => $version->policy_id,
                'policy_version_id' => $version->id,
                'employee_id' => $emp->id,
                'effective_from' => '2020-01-01',
                'assigned_by' => $actorId,
            ]);
        }
    }

    protected function createSnapshotVersion(
        Policy $policy,
        array $rules,
        string $applicability,
        string $effectiveFrom,
        array $employeeIds,
        ?int $actorId,
        ?string $note = null
    ): PolicyVersion {
        $nextVersion = ((int) PolicyVersion::where('policy_id', $policy->id)->max('version_number')) + 1;

        return PolicyVersion::create([
            'policy_id' => $policy->id,
            'version_number' => $nextVersion,
            'name' => $rules['name'] ?? $policy->name,
            'shift_id' => $rules['shift_id'] ?? $policy->shift_id,
            'late_grace' => (int) ($rules['late_grace'] ?? $policy->late_grace),
            'early_grace' => (int) ($rules['early_grace'] ?? $policy->early_grace),
            'half_day_hours' => (float) ($rules['half_day_hours'] ?? $policy->half_day_hours),
            'full_day_hours' => (float) ($rules['full_day_hours'] ?? $policy->full_day_hours),
            'ot_grace' => (int) ($rules['ot_grace'] ?? $policy->ot_grace),
            'min_ot_mins' => (int) ($rules['min_ot_mins'] ?? $policy->min_ot_mins),
            'applicability' => $applicability,
            'effective_from' => $effectiveFrom,
            'employee_ids' => array_values(array_map('intval', $employeeIds)),
            'snapshot' => $rules,
            'changed_by' => $actorId,
            'change_note' => $note,
        ]);
    }

    public function resolveTargetEmployees(string $applicability, array $selectedIds = []): Collection
    {
        if ($applicability === 'selected') {
            $ids = array_values(array_unique(array_filter(array_map('intval', $selectedIds))));
            if (empty($ids)) {
                return collect();
            }
            return Employee::attendanceEligible()->whereIn('id', $ids)->get();
        }

        return Employee::attendanceEligible()->get();
    }

    /**
     * Save or update a policy with explicit applicability, effective_from date,
     * historical version preservation, baseline snapshots, and payroll impact scan.
     */
    public function savePolicyWithVersion(array $input, User $actor, ?int $policyId = null, ?string $ip = null): array
    {
        $effectiveFrom = !empty($input['effective_from'])
            ? Carbon::parse($input['effective_from'])->format('Y-m-d')
            : Carbon::today()->format('Y-m-d');

        $todayStr = Carbon::today()->format('Y-m-d');
        $isBackdated = $effectiveFrom < $todayStr;
        $isFuture = $effectiveFrom > $todayStr;

        if ($isBackdated && !$actor->isAdmin()) {
            throw new AuthorizationException('Only Administrators or Super Admins can create or modify backdated policies.');
        }

        $applicability = ($input['applicability'] ?? null) === 'selected' ? 'selected' : 'all';
        $requestedEmpIds = array_values(array_unique(array_filter(array_map('intval', $input['employee_ids'] ?? []))));

        $rules = [
            'name' => $input['name'],
            'shift_id' => (int) $input['shift_id'],
            'late_grace' => (int) $input['late_grace'],
            'early_grace' => (int) $input['early_grace'],
            'half_day_hours' => (float) $input['half_day_hours'],
            'full_day_hours' => (float) $input['full_day_hours'],
            'ot_grace' => (int) $input['ot_grace'],
            'min_ot_mins' => (int) $input['min_ot_mins'],
        ];

        $result = DB::transaction(function () use (
            $policyId,
            $rules,
            $applicability,
            $requestedEmpIds,
            $effectiveFrom,
            $isFuture,
            $actor,
            $input
        ) {
            $isUpdate = $policyId !== null;
            $beforeData = null;
            $priorVersion = null;

            if ($isUpdate) {
                $policy = Policy::findOrFail($policyId);
                $beforeData = $policy->toArray();

                if (Schema::hasTable('policy_versions') && PolicyVersion::where('policy_id', $policy->id)->count() === 0) {
                    $priorVersion = $this->createSnapshotVersion(
                        $policy,
                        $beforeData,
                        $policy->applicability ?? 'all',
                        $policy->effective_from
                            ? Carbon::parse($policy->effective_from)->format('Y-m-d')
                            : '2020-01-01',
                        $policy->employees()->pluck('id')->all(),
                        $actor->id,
                        'Initial baseline version'
                    );
                }

                if (!$isFuture) {
                    $policy->update(array_merge($rules, [
                        'applicability' => $applicability,
                        'effective_from' => $effectiveFrom,
                        'updated_by' => $actor->id,
                    ]));
                } else {
                    $policy->update(['updated_by' => $actor->id]);
                }
            } else {
                $code = 'pol-' . strtolower(substr(preg_replace('/[^a-zA-Z0-9]/', '', $rules['name']), 0, 8)) . '-' . rand(10, 99);
                $policy = Policy::create(array_merge($rules, [
                    'code' => $code,
                    'applicability' => $applicability,
                    'effective_from' => $effectiveFrom,
                    'created_by' => $actor->id,
                    'updated_by' => $actor->id,
                ]));
            }

            // Target employees:
            // On explicit applicability passed OR new policy, assign target employees.
            // If legacy edit omits applicability & employee_ids cleanly, preserve existing policy assignees.
            $hasExplicitApplicability = array_key_exists('applicability', $input) || array_key_exists('employee_ids', $input);
            if ($hasExplicitApplicability || !$isUpdate) {
                $targetEmployees = $this->resolveTargetEmployees($applicability, $requestedEmpIds);
            } else {
                $targetEmployees = Employee::attendanceEligible()
                    ->where('policy_id', $policy->id)
                    ->get();
            }

            $targetEmpIds = $targetEmployees->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

            // Preserve baseline assignments for existing assignees of this policy (including unselected ones)
            // BEFORE applying new effective assignments!
            if (Schema::hasTable('policy_assignments') && Schema::hasTable('policy_versions')) {
                $existingOnPolicy = Employee::attendanceEligible()
                    ->where('policy_id', $policy->id)
                    ->get();

                foreach ($existingOnPolicy as $existingEmp) {
                    $this->ensureBaselineAssignment($existingEmp, $effectiveFrom, $priorVersion, $actor->id);
                }
                foreach ($targetEmployees as $tEmp) {
                    $this->ensureBaselineAssignment($tEmp, $effectiveFrom, null, $actor->id);
                }
            }

            $version = Schema::hasTable('policy_versions')
                ? $this->createSnapshotVersion(
                    $policy,
                    $rules,
                    $applicability,
                    $effectiveFrom,
                    $targetEmpIds,
                    $actor->id,
                    $input['change_note'] ?? ($isUpdate ? 'Policy updated' : 'Policy created')
                )
                : null;

            if (Schema::hasTable('policy_assignments') && $version) {
                foreach ($targetEmpIds as $empId) {
                    PolicyAssignment::create([
                        'policy_id' => $policy->id,
                        'policy_version_id' => $version->id,
                        'employee_id' => $empId,
                        'effective_from' => $effectiveFrom,
                        'assigned_by' => $actor->id,
                    ]);
                }
            }

            // Update live employees.policy_id only when effective immediately / backdated
            if (!$isFuture) {
                if ($hasExplicitApplicability && $applicability === 'selected') {
                    Employee::where('policy_id', $policy->id)
                        ->when(!empty($targetEmpIds), fn ($q) => $q->whereNotIn('id', $targetEmpIds))
                        ->update(['policy_id' => null]);
                }
                if (!empty($targetEmpIds)) {
                    Employee::whereIn('id', $targetEmpIds)->update(['policy_id' => $policy->id]);
                }
            }

            return [
                'policy' => $policy->fresh(['shift']),
                'version' => $version,
                'target_employee_ids' => $targetEmpIds,
                'before_data' => $beforeData,
                'is_update' => $isUpdate,
            ];
        });

        $policy = $result['policy'];
        $version = $result['version'];
        $targetEmpIds = $result['target_employee_ids'];

        $this->auditService->log(
            $result['is_update'] ? 'Policy Updated' : 'Policy Created',
            'Policy',
            ($result['is_update'] ? "Updated" : "Created") . " policy '{$policy->name}' (effective {$effectiveFrom}, applicability: {$applicability}, " . count($targetEmpIds) . " employee(s)).",
            $actor,
            $result['before_data'],
            [
                'policy' => $policy->toArray(),
                'version' => $version?->toArray(),
                'effective_from' => $effectiveFrom,
                'applicability' => $applicability,
                'employee_ids' => $targetEmpIds,
            ],
            $ip
        );

        // Re-evaluate attendance records from effective_from onward only for target employees
        if (!empty($targetEmpIds) && !$isFuture) {
            $this->attendanceService->recalculateEmployeeAttendanceFromDate($targetEmpIds, $effectiveFrom);
        }

        $impact = $version
            ? $this->detectAndNotifyPayrollImpact($policy, $version, $targetEmpIds, $effectiveFrom, $actor)
            : ['recalculation_required' => false, 'affected_months' => [], 'affected_count' => 0, 'alerts' => []];

        return [
            'policy' => $policy,
            'version' => $version,
            'effective_from' => $effectiveFrom,
            'applicability' => $applicability,
            'assigned_employee_ids' => $targetEmpIds,
            'impact' => $impact,
        ];
    }

    /**
     * Assign a policy with explicit applicability & effective_from date.
     */
    public function assignPolicyWithEffectiveDate(
        Policy $policy,
        string $applicability,
        array $employeeIds,
        string $effectiveFrom,
        User $actor,
        ?string $ip = null
    ): array {
        $effectiveDate = Carbon::parse($effectiveFrom)->format('Y-m-d');
        $todayStr = Carbon::today()->format('Y-m-d');
        $isBackdated = $effectiveDate < $todayStr;
        $isFuture = $effectiveDate > $todayStr;

        if ($isBackdated && !$actor->isAdmin()) {
            throw new AuthorizationException('Only Administrators or Super Admins can backdate policy assignments.');
        }

        $targetEmployees = $this->resolveTargetEmployees($applicability, $employeeIds);
        $targetEmpIds = $targetEmployees->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

        $previouslyOnPolicy = Employee::where('policy_id', $policy->id)->get();
        $removedEmpIds = $previouslyOnPolicy
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->reject(fn ($id) => in_array($id, $targetEmpIds, true))
            ->values()
            ->all();

        $version = DB::transaction(function () use ($policy, $targetEmployees, $targetEmpIds, $previouslyOnPolicy, $removedEmpIds, $applicability, $effectiveDate, $isFuture, $actor) {
            if (Schema::hasTable('policy_assignments') && Schema::hasTable('policy_versions')) {
                foreach ($previouslyOnPolicy as $prevEmp) {
                    $this->ensureBaselineAssignment($prevEmp, $effectiveDate, null, $actor->id);
                }
                foreach ($targetEmployees as $tEmp) {
                    $this->ensureBaselineAssignment($tEmp, $effectiveDate, null, $actor->id);
                }
            }

            $ver = Schema::hasTable('policy_versions')
                ? $this->createSnapshotVersion(
                    $policy,
                    [
                        'name' => $policy->name,
                        'shift_id' => $policy->shift_id,
                        'late_grace' => $policy->late_grace,
                        'early_grace' => $policy->early_grace,
                        'half_day_hours' => $policy->half_day_hours,
                        'full_day_hours' => $policy->full_day_hours,
                        'ot_grace' => $policy->ot_grace,
                        'min_ot_mins' => $policy->min_ot_mins,
                    ],
                    $applicability,
                    $effectiveDate,
                    $targetEmpIds,
                    $actor->id,
                    'Policy assigned to employees'
                )
                : null;

            if (Schema::hasTable('policy_assignments') && $ver) {
                if (!empty($removedEmpIds)) {
                    PolicyAssignment::where('policy_id', $policy->id)
                        ->whereIn('employee_id', $removedEmpIds)
                        ->whereDate('effective_from', '>=', $effectiveDate)
                        ->delete();
                }
                foreach ($targetEmpIds as $empId) {
                    PolicyAssignment::create([
                        'policy_id' => $policy->id,
                        'policy_version_id' => $ver->id,
                        'employee_id' => $empId,
                        'effective_from' => $effectiveDate,
                        'assigned_by' => $actor->id,
                    ]);
                }
            }

            if (!$isFuture) {
                $policy->applicability = $applicability;
                $policy->effective_from = $effectiveDate;
                $policy->updated_by = $actor->id;
                $policy->save();

                if (!empty($removedEmpIds)) {
                    Employee::whereIn('id', $removedEmpIds)
                        ->where('policy_id', $policy->id)
                        ->update(['policy_id' => null]);
                }
                if (!empty($targetEmpIds)) {
                    Employee::whereIn('id', $targetEmpIds)->update(['policy_id' => $policy->id]);
                }
            }

            return $ver;
        });

        $this->auditService->log(
            'Policy Assigned',
            'Policy',
            "Assigned policy '{$policy->name}' effective {$effectiveDate} ({$applicability}) to " . count($targetEmpIds) . " employee(s).",
            $actor,
            null,
            [
                'policy_id' => $policy->id,
                'policy_version_id' => $version?->id,
                'effective_from' => $effectiveDate,
                'applicability' => $applicability,
                'employee_ids' => $targetEmpIds,
            ],
            $ip
        );

        if (!empty($targetEmpIds) && !$isFuture) {
            $this->attendanceService->recalculateEmployeeAttendanceFromDate($targetEmpIds, $effectiveDate);
        }

        $impact = $version
            ? $this->detectAndNotifyPayrollImpact($policy, $version, $targetEmpIds, $effectiveDate, $actor)
            : ['recalculation_required' => false, 'affected_months' => [], 'affected_count' => 0, 'alerts' => []];

        return [
            'policy' => $policy,
            'version' => $version,
            'effective_from' => $effectiveDate,
            'assigned_employee_ids' => $targetEmpIds,
            'impact' => $impact,
        ];
    }

    /**
     * Check whether a policy change impacts already-calculated PayrollMonths/Items
     * and record pending recalculation alerts + notify Administrators.
     */
    public function detectAndNotifyPayrollImpact(
        Policy $policy,
        PolicyVersion $version,
        array $targetEmployeeIds,
        string $effectiveFrom,
        User $actor
    ): array {
        if (empty($targetEmployeeIds) || !Schema::hasTable('payroll_recalculation_logs')) {
            return ['recalculation_required' => false, 'affected_months' => [], 'affected_count' => 0, 'alerts' => []];
        }

        $effectiveMonth = Carbon::parse($effectiveFrom)->format('Y-m');
        $candidateMonths = PayrollMonth::where('payroll_run', true)
            ->where('month', '>=', $effectiveMonth)
            ->orderBy('month')
            ->get();

        $affectedMonths = [];
        $createdAlerts = [];

        foreach ($candidateMonths as $mState) {
            $items = PayrollItem::with('employee')
                ->where('payroll_month_id', $mState->id)
                ->whereIn('employee_id', $targetEmployeeIds)
                ->get()
                ->keyBy('employee_id');

            if ($items->isEmpty()) {
                continue;
            }

            $empIdsInMonth = $items->keys()->map(fn ($id) => (int) $id)->values()->all();
            // Ensure attendance records for this month reflect date-scoped policy values before projecting
            $monthStart = Carbon::createFromFormat('Y-m', $mState->month)->startOfMonth()->format('Y-m-d');
            $monthEnd = Carbon::createFromFormat('Y-m', $mState->month)->endOfMonth()->format('Y-m-d');
            $rangeStart = max($effectiveFrom, $monthStart);
            if ($rangeStart <= $monthEnd) {
                $this->attendanceService->recalculateEmployeeAttendanceFromDate($empIdsInMonth, $rangeStart, $monthEnd);
            }

            $projectedRows = $this->payrollService->calculateSalaryMaster($mState->month, null, $empIdsInMonth);
            $projectedByEmp = collect($projectedRows)->keyBy(fn ($r) => $r['employee']->id);

            $monthAffectedCount = 0;
            $firmIdsToNotify = [];

            foreach ($items as $empId => $item) {
                $proj = $projectedByEmp->get($empId);
                if (!$proj) {
                    continue;
                }

                $oldNet = round((float) $item->net_payable, 2);
                $newNet = round((float) $proj['net_payable'], 2);
                $delta = round($newNet - $oldNet, 2);

                $oldSnapshot = [
                    'base_salary' => (float) $item->base_salary,
                    'working_days' => (int) $item->working_days,
                    'days_worked' => (float) $item->days_worked,
                    'late_mins' => (int) $item->late_mins,
                    'late_deduction' => (float) $item->late_deduction,
                    'early_mins' => (int) $item->early_mins,
                    'early_deduction' => (float) $item->early_deduction,
                    'ot_mins' => (int) $item->ot_mins,
                    'ot_pay' => (float) $item->ot_pay,
                    'gross_earnings' => (float) $item->gross_earnings,
                    'total_deductions' => (float) $item->total_deductions,
                    'net_payable' => $oldNet,
                ];
                $newSnapshot = [
                    'base_salary' => (float) $proj['employee']->salary,
                    'working_days' => (int) $proj['attendance']['working_days'],
                    'days_worked' => (float) $proj['attendance']['days_worked'],
                    'late_mins' => (int) $proj['attendance']['late_mins'],
                    'late_deduction' => (float) $proj['late_deduction'],
                    'early_mins' => (int) $proj['attendance']['early_mins'],
                    'early_deduction' => (float) $proj['early_deduction'],
                    'ot_mins' => (int) $proj['attendance']['ot_mins'],
                    'ot_pay' => (float) $proj['ot_pay'],
                    'gross_earnings' => (float) $proj['gross_earnings'],
                    'total_deductions' => (float) $proj['total_deductions'],
                    'net_payable' => $newNet,
                ];

                // Flag whenever net or any attendance deduction/OT changed
                $hasDiff = $delta != 0.0
                    || $oldSnapshot['late_mins'] !== $newSnapshot['late_mins']
                    || $oldSnapshot['early_mins'] !== $newSnapshot['early_mins']
                    || $oldSnapshot['ot_mins'] !== $newSnapshot['ot_mins']
                    || abs($oldSnapshot['days_worked'] - $newSnapshot['days_worked']) > 0.001;

                if (!$hasDiff) {
                    continue;
                }

                $log = PayrollRecalculationLog::updateOrCreate(
                    [
                        'month' => $mState->month,
                        'employee_id' => $empId,
                        'status' => 'pending',
                    ],
                    [
                        'policy_id' => $policy->id,
                        'policy_version_id' => $version->id,
                        'is_paid_snapshot' => (bool) ($mState->finalized || $mState->locked),
                        'previous_net_payable' => $oldNet,
                        'new_net_payable' => $newNet,
                        'delta_amount' => $delta,
                        'old_snapshot' => $oldSnapshot,
                        'new_snapshot' => $newSnapshot,
                        'notes' => "Policy '{$policy->name}' (v{$version->version_number}) effective {$effectiveFrom}",
                    ]
                );

                $createdAlerts[] = $log->load(['employee:id,emp_code,name,firm_id', 'policy:id,name']);
                $monthAffectedCount++;
                if ($item->employee?->firm_id) {
                    $firmIdsToNotify[] = (int) $item->employee->firm_id;
                }
            }

            if ($monthAffectedCount > 0) {
                $affectedMonths[] = [
                    'month' => $mState->month,
                    'is_paid' => (bool) ($mState->finalized || $mState->locked),
                    'affected_employees_count' => $monthAffectedCount,
                ];

                $firmIdsToNotify = array_values(array_unique($firmIdsToNotify));
                if (empty($firmIdsToNotify)) {
                    $this->notificationService->notifyHrManagersAndAdmins(
                        'payroll_recalculation',
                        "Salary Recalculation Needed ({$mState->month})",
                        "Policy '{$policy->name}' effective {$effectiveFrom} impacts {$monthAffectedCount} employee(s) in {$mState->month}.",
                        '/payroll',
                        ['month' => $mState->month, 'policy_id' => $policy->id, 'effective_from' => $effectiveFrom],
                        null
                    );
                } else {
                    foreach ($firmIdsToNotify as $fid) {
                        $this->notificationService->notifyHrManagersAndAdmins(
                            'payroll_recalculation',
                            "Salary Recalculation Needed ({$mState->month})",
                            "Policy '{$policy->name}' effective {$effectiveFrom} impacts {$monthAffectedCount} employee(s) in {$mState->month}.",
                            '/payroll',
                            ['month' => $mState->month, 'policy_id' => $policy->id, 'effective_from' => $effectiveFrom],
                            $fid
                        );
                    }
                }
            }
        }

        return [
            'recalculation_required' => count($createdAlerts) > 0,
            'affected_months' => $affectedMonths,
            'affected_count' => count($createdAlerts),
            'alerts' => $createdAlerts,
        ];
    }

    /**
     * Execute recalculation for individual, selected, or all affected employees in a payroll month.
     * - Unlocked/unpaid: recalculates PayrollItem using date-scoped rules while logging history.
     * - Finalized/paid: leaves PayrollItem immutable and creates an Arrears/Adjustment awaiting authorization.
     */
    public function recalculatePayroll(
        string $monthStr,
        array $employeeIds,
        User $actor,
        ?string $arrearsMonth = null,
        ?string $notes = null,
        ?string $ip = null
    ): array {
        if (!$actor->isAdmin()) {
            throw new AuthorizationException('Only Administrators or Super Admins are authorized to recalculate salaries.');
        }

        $mState = $this->payrollService->getMonthState($monthStr);
        $isPaidMonth = (bool) ($mState->finalized || $mState->locked);

        $pendingLogs = PayrollRecalculationLog::where('month', $monthStr)
            ->where('status', 'pending')
            ->get()
            ->keyBy('employee_id');

        $targetEmpIds = array_values(array_unique(array_filter(array_map('intval', $employeeIds))));
        if (empty($targetEmpIds)) {
            $targetEmpIds = $pendingLogs->keys()->map(fn ($id) => (int) $id)->values()->all();
        }
        if (empty($targetEmpIds)) {
            $targetEmpIds = PayrollItem::where('payroll_month_id', $mState->id)
                ->pluck('employee_id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();
        }

        if (empty($targetEmpIds)) {
            return [
                'mode' => $isPaidMonth ? 'arrears' : 'recalculated',
                'recalculated_count' => 0,
                'arrears_count' => 0,
                'logs' => [],
            ];
        }

        $monthStart = Carbon::createFromFormat('Y-m', $monthStr)->startOfMonth()->format('Y-m-d');
        $monthEnd = Carbon::createFromFormat('Y-m', $monthStr)->endOfMonth()->format('Y-m-d');
        $this->attendanceService->recalculateEmployeeAttendanceFromDate($targetEmpIds, $monthStart, $monthEnd);

        $recalcRows = $this->payrollService->calculateSalaryMaster($monthStr, null, $targetEmpIds);
        $existingItems = PayrollItem::where('payroll_month_id', $mState->id)
            ->whereIn('employee_id', $targetEmpIds)
            ->get()
            ->keyBy('employee_id');

        $targetArrearsMonth = $arrearsMonth ?: $this->resolveNextOpenMonth($monthStr);

        $resultLogs = DB::transaction(function () use (
            $mState,
            $monthStr,
            $isPaidMonth,
            $recalcRows,
            $existingItems,
            $pendingLogs,
            $targetArrearsMonth,
            $actor,
            $notes
        ) {
            $logs = [];
            $previewByEmp = collect($mState->attendance_preview_rows ?? [])->keyBy('employee_id');

            foreach ($recalcRows as $row) {
                $emp = $row['employee'];
                $att = $row['attendance'];
                $existing = $existingItems->get($emp->id);
                $pending = $pendingLogs->get($emp->id);

                $oldNet = $existing ? round((float) $existing->net_payable, 2) : 0.0;
                $newNet = round((float) $row['net_payable'], 2);
                $delta = round($newNet - $oldNet, 2);

                $oldSnapshot = $existing ? [
                    'base_salary' => (float) $existing->base_salary,
                    'working_days' => (int) $existing->working_days,
                    'days_worked' => (float) $existing->days_worked,
                    'late_mins' => (int) $existing->late_mins,
                    'late_deduction' => (float) $existing->late_deduction,
                    'early_mins' => (int) $existing->early_mins,
                    'early_deduction' => (float) $existing->early_deduction,
                    'ot_mins' => (int) $existing->ot_mins,
                    'ot_pay' => (float) $existing->ot_pay,
                    'gross_earnings' => (float) $existing->gross_earnings,
                    'total_deductions' => (float) $existing->total_deductions,
                    'net_payable' => $oldNet,
                    'component_values' => $existing->component_values,
                ] : null;

                $newSnapshot = [
                    'base_salary' => (float) $emp->salary,
                    'working_days' => (int) $att['working_days'],
                    'days_worked' => (float) $att['days_worked'],
                    'late_mins' => (int) $att['late_mins'],
                    'late_deduction' => (float) $row['late_deduction'],
                    'early_mins' => (int) $att['early_mins'],
                    'early_deduction' => (float) $row['early_deduction'],
                    'ot_mins' => (int) $att['ot_mins'],
                    'ot_pay' => (float) $row['ot_pay'],
                    'gross_earnings' => (float) $row['gross_earnings'],
                    'total_deductions' => (float) $row['total_deductions'],
                    'net_payable' => $newNet,
                    'component_values' => $row['component_values'],
                ];

                if ($isPaidMonth) {
                    // NEVER silently mutate finalized/paid PayrollItem rows!
                    $adhoc = null;
                    if ($delta != 0.0 && Schema::hasTable('payroll_adhoc_adjustments')) {
                        $adhoc = PayrollAdhocAdjustment::create([
                            'employee_id' => $emp->id,
                            'month' => $targetArrearsMonth,
                            'type' => $delta > 0 ? 'addition' : 'deduction',
                            'reason' => "Policy Arrears ({$monthStr})",
                            'amount' => abs($delta),
                            'notes' => trim("Adjustment for finalized {$monthStr}: Old ₹{$oldNet} -> Recalculated ₹{$newNet}. " . ($notes ?: '')),
                            'source' => 'policy_arrears',
                            'status' => 'pending_authorization',
                            'created_by' => $actor->id,
                        ]);
                    }

                    $logData = [
                        'month' => $monthStr,
                        'policy_id' => $pending?->policy_id,
                        'policy_version_id' => $pending?->policy_version_id,
                        'employee_id' => $emp->id,
                        'status' => 'arrears_generated',
                        'is_paid_snapshot' => true,
                        'previous_net_payable' => $oldNet,
                        'new_net_payable' => $newNet,
                        'delta_amount' => $delta,
                        'old_snapshot' => $oldSnapshot,
                        'new_snapshot' => $newSnapshot,
                        'adhoc_adjustment_id' => $adhoc?->id,
                        'arrears_month' => $targetArrearsMonth,
                        'recalculated_by' => $actor->id,
                        'recalculated_at' => now(),
                        'notes' => $notes ?: ($delta != 0.0 ? "Arrears queued for {$targetArrearsMonth} (awaiting authorization)." : 'No net difference against paid salary.'),
                    ];

                    if ($pending) {
                        $pending->update($logData);
                        $logs[] = $pending->fresh(['employee:id,emp_code,name', 'adhocAdjustment']);
                    } else {
                        $logs[] = PayrollRecalculationLog::create($logData)->load(['employee:id,emp_code,name', 'adhocAdjustment']);
                    }
                } else {
                    // Prevent duplicate PayrollItem entries by updating existing row in-place
                    $existingComp = is_array($existing?->component_values) ? $existing->component_values : [];
                    $historyTrail = $existingComp['_RECALCULATION_HISTORY'] ?? [];
                    if ($oldSnapshot) {
                        $historyTrail[] = [
                            'recalculated_at' => now()->toIso8601String(),
                            'recalculated_by' => $actor->name,
                            'previous_net_payable' => $oldNet,
                            'new_net_payable' => $newNet,
                            'delta_amount' => $delta,
                        ];
                    }
                    $compValues = $row['component_values'];
                    $compValues['_RECALCULATION_HISTORY'] = $historyTrail;

                    PayrollItem::updateOrCreate(
                        [
                            'payroll_month_id' => $mState->id,
                            'employee_id' => $emp->id,
                        ],
                        [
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
                            'component_values' => $compValues,
                        ]
                    );

                    // Sync attendance_preview_rows for this employee
                    $shift = $row['shift'];
                    $previewByEmp->put($emp->id, [
                        'employee_id' => $emp->id,
                        'emp_code' => $emp->emp_code,
                        'name' => $emp->name,
                        'designation' => $emp->designation,
                        'department' => $emp->department,
                        'firm_name' => $emp->firm ? $emp->firm->name : 'Unassigned',
                        'shift_name' => $shift->name ?? 'General shift',
                        'shift_time' => "{$shift->start_time}–{$shift->end_time}",
                        'total_days' => $att['total_days'],
                        'working_days' => $att['working_days'],
                        'days_worked' => $att['days_worked'],
                        'present_days' => $att['present_days'],
                        'holidays_count' => $att['holidays_count'],
                        'weekly_off_count' => $att['weekly_off_count'],
                        'paid_leave_days' => $att['paid_leave_days'] ?? 0,
                        'lwp_days' => $att['lwp_days'],
                        'absent_days' => $att['absent_days'],
                        'half_days' => $att['half_days'],
                        'missed_punch_days' => $att['missed_punch_days'] ?? 0,
                        'worked_hours' => $att['worked_hours'],
                        'late_mins' => $att['late_mins'],
                        'early_mins' => $att['early_mins'],
                        'deduction_mins' => (int) ($att['late_mins'] + $att['early_mins']),
                        'ot_mins' => $att['ot_mins'],
                    ]);

                    $logData = [
                        'month' => $monthStr,
                        'policy_id' => $pending?->policy_id,
                        'policy_version_id' => $pending?->policy_version_id,
                        'employee_id' => $emp->id,
                        'status' => 'recalculated',
                        'is_paid_snapshot' => false,
                        'previous_net_payable' => $oldNet,
                        'new_net_payable' => $newNet,
                        'delta_amount' => $delta,
                        'old_snapshot' => $oldSnapshot,
                        'new_snapshot' => $newSnapshot,
                        'recalculated_by' => $actor->id,
                        'recalculated_at' => now(),
                        'notes' => $notes ?: 'Recalculated salary with effective policy periods.',
                    ];

                    if ($pending) {
                        $pending->update($logData);
                        $logs[] = $pending->fresh(['employee:id,emp_code,name']);
                    } else {
                        $logs[] = PayrollRecalculationLog::create($logData)->load(['employee:id,emp_code,name']);
                    }
                }
            }

            if (!$isPaidMonth) {
                $mState->attendance_preview_rows = $previewByEmp->values()->all();
                $mState->payroll_run = true;
                $mState->payroll_run_at = now();
                $mState->save();
            }

            return $logs;
        });

        $this->auditService->log(
            $isPaidMonth ? 'Payroll Arrears Generated' : 'Payroll Recalculated',
            'Payroll',
            $isPaidMonth
                ? "Generated policy arrears against finalized {$monthStr} into {$targetArrearsMonth} for " . count($resultLogs) . " employee(s)."
                : "Recalculated {$monthStr} payroll for " . count($resultLogs) . " employee(s).",
            $actor,
            null,
            [
                'month' => $monthStr,
                'is_paid' => $isPaidMonth,
                'arrears_month' => $isPaidMonth ? $targetArrearsMonth : null,
                'employee_ids' => $targetEmpIds,
                'count' => count($resultLogs),
            ],
            $ip
        );

        return [
            'mode' => $isPaidMonth ? 'arrears' : 'recalculated',
            'recalculated_count' => $isPaidMonth ? 0 : count($resultLogs),
            'arrears_count' => $isPaidMonth ? count($resultLogs) : 0,
            'arrears_month' => $isPaidMonth ? $targetArrearsMonth : null,
            'logs' => $resultLogs,
        ];
    }

    public function authorizeArrears(int $adhocId, User $actor, string $decision = 'approve', ?string $ip = null): PayrollAdhocAdjustment
    {
        if (!$actor->isAdmin()) {
            throw new AuthorizationException('Only Administrators or Super Admins can authorize policy arrears adjustments.');
        }

        $adj = PayrollAdhocAdjustment::with('employee')->findOrFail($adhocId);
        $newStatus = $decision === 'reject' ? 'rejected' : 'approved';
        $before = $adj->toArray();

        $adj->status = $newStatus;
        $adj->authorized_by = $actor->id;
        $adj->authorized_at = now();
        $adj->save();

        // Sync unlocked payroll month if already run
        $mState = $this->payrollService->getMonthState($adj->month);
        if ($mState->payroll_run && !$mState->finalized && !$mState->locked) {
            $this->payrollService->executePayrollRun($adj->month);
        }

        $this->auditService->log(
            $newStatus === 'approved' ? 'Policy Arrears Authorized' : 'Policy Arrears Rejected',
            'Payroll',
            ucfirst($newStatus) . " arrears ({$adj->type} ₹{$adj->amount}) for {$adj->employee?->name} in {$adj->month}.",
            $actor,
            $before,
            $adj->toArray(),
            $ip
        );

        return $adj->fresh(['employee.firm:id,name', 'creator:id,name', 'authorizer:id,name']);
    }

    protected function resolveNextOpenMonth(string $monthStr): string
    {
        $cursor = Carbon::createFromFormat('Y-m', $monthStr)->addMonth();
        for ($i = 0; $i < 6; $i++) {
            $candidate = $cursor->format('Y-m');
            $m = PayrollMonth::where('month', $candidate)->first();
            if (!$m || (!$m->finalized && !$m->locked)) {
                return $candidate;
            }
            $cursor->addMonth();
        }
        return Carbon::createFromFormat('Y-m', $monthStr)->addMonth()->format('Y-m');
    }
}
