<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Firm;
use App\Models\PayrollAdhocAdjustment;
use App\Models\PayrollItem;
use App\Models\PayrollMonth;
use App\Models\PayrollRecalculationLog;
use App\Models\SalaryComponent;
use App\Models\SalaryStructure;
use App\Services\AuditService;
use App\Services\NotificationService;
use App\Services\PayrollService;
use App\Services\PolicyVersioningService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class PayrollController extends Controller
{
    protected PayrollService $payrollService;
    protected AuditService $auditService;
    protected NotificationService $notificationService;

    public function __construct(
        PayrollService $payrollService,
        AuditService $auditService,
        NotificationService $notificationService
    ) {
        $this->payrollService = $payrollService;
        $this->auditService = $auditService;
        $this->notificationService = $notificationService;
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $monthStr = $request->query('month');
        if (!$monthStr && $request->filled('from_date')) {
            $monthStr = substr((string) $request->query('from_date'), 0, 7);
        }
        $monthStr = $monthStr ?: '2026-11';
        $firmFilter = $request->query('firm', 'all');

        $rawEmpIds = $request->query('employee_ids');
        $filterEmpIds = [];
        if (is_array($rawEmpIds)) {
            $filterEmpIds = array_values(array_filter(array_map('intval', $rawEmpIds)));
        } elseif (is_string($rawEmpIds) && trim($rawEmpIds) !== '') {
            $filterEmpIds = array_values(array_filter(array_map('intval', explode(',', $rawEmpIds))));
        }

        $monthState = $this->payrollService->getMonthState($monthStr);
        $pendingCheck = $this->payrollService->checkPendingApprovalsInMonth($monthStr, $firmFilter);

        // RBAC: If employee, only return own salary row
        if ($user->isEmployee()) {
            if (!$user->employee) {
                return response()->json(['status' => 'error', 'message' => 'No employee profile linked.'], 403);
            }

            $allRows = $this->payrollService->calculateSalaryMaster($monthStr);
            $myRow = null;
            foreach ($allRows as $r) {
                if ($r['employee']->id === $user->employee->id) {
                    $myRow = $r;
                    break;
                }
            }

            return response()->json([
                'status' => 'success',
                'month' => $monthStr,
                'month_state' => $monthState,
                'pending_approvals' => $pendingCheck,
                'rows' => $myRow ? [$myRow] : [],
                'total_net_payable' => $myRow ? $myRow['net_payable'] : 0,
            ]);
        }

        // Admin / HR view: show zero data before attendance is saved or submitted for this month
        if (!$monthState->attendance_saved && !$monthState->attendance_submitted) {
            return response()->json([
                'status' => 'success',
                'month' => $monthStr,
                'firm' => $firmFilter,
                'month_state' => $monthState,
                'pending_approvals' => $pendingCheck,
                'submitted_attendance_rows' => [],
                'rows' => [],
                'total_net_payable' => 0,
            ]);
        }

        // While month is unlocked and payroll has not been run yet, always refresh live attendance metrics
        // so fixes/punches/regularizations immediately align with the Monthly Attendance Report.
        if (!$monthState->locked && !$monthState->payroll_run) {
            $submittedAttendanceRows = $this->payrollService->calculateAttendancePreview(
                $monthStr,
                $monthState->submitted_firm_ids ?: null,
                $monthState->submitted_employee_ids ?: null
            );
        } else {
            $submittedAttendanceRows = $monthState->attendance_preview_rows;
            if (!is_array($submittedAttendanceRows) || empty($submittedAttendanceRows)) {
                $submittedAttendanceRows = $this->payrollService->calculateAttendancePreview(
                    $monthStr,
                    $monthState->submitted_firm_ids ?: null,
                    $monthState->submitted_employee_ids ?: null
                );
            }
        }

        if ($firmFilter && $firmFilter !== 'all') {
            $submittedAttendanceRows = array_values(array_filter(
                $submittedAttendanceRows,
                fn($r) => ($r['firm_name'] ?? '') === $firmFilter
            ));
        }

        if (!$monthState->attendance_submitted || !$monthState->payroll_run) {
            return response()->json([
                'status' => 'success',
                'month' => $monthStr,
                'firm' => $firmFilter,
                'month_state' => $monthState,
                'pending_approvals' => $pendingCheck,
                'submitted_attendance_rows' => $submittedAttendanceRows,
                'rows' => [],
                'total_net_payable' => 0,
            ]);
        }

        $onlyEmployeeIds = (!empty($monthState->submitted_employee_ids) && is_array($monthState->submitted_employee_ids))
            ? $monthState->submitted_employee_ids
            : null;

        if (!empty($filterEmpIds)) {
            $onlyEmployeeIds = $onlyEmployeeIds !== null
                ? array_values(array_intersect(array_map('intval', $onlyEmployeeIds), $filterEmpIds))
                : $filterEmpIds;
        }

        $salaryRows = $this->payrollService->getPersistedSalaryRows($monthStr, $firmFilter, $onlyEmployeeIds);
        if (empty($salaryRows) && !$monthState->finalized && !$monthState->locked && empty($filterEmpIds)) {
            $salaryRows = $this->payrollService->calculateSalaryMaster($monthStr, $firmFilter, $onlyEmployeeIds);
        }
        $totalNetPayable = array_sum(array_column($salaryRows, 'net_payable'));

        $recalcAlerts = Schema::hasTable('payroll_recalculation_logs')
            ? PayrollRecalculationLog::with(['employee:id,emp_code,name,department,firm_id', 'policy:id,name', 'policyVersion:id,version_number,effective_from'])
                ->where('month', $monthStr)
                ->where('status', 'pending')
                ->orderByDesc('id')
                ->get()
            : collect();

        $recalcHistory = Schema::hasTable('payroll_recalculation_logs')
            ? PayrollRecalculationLog::with(['employee:id,emp_code,name', 'recalculatedByUser:id,name', 'adhocAdjustment:id,month,type,amount,status'])
                ->where('month', $monthStr)
                ->whereIn('status', ['recalculated', 'arrears_generated'])
                ->orderByDesc('id')
                ->limit(50)
                ->get()
            : collect();

        return response()->json([
            'status' => 'success',
            'month' => $monthStr,
            'firm' => $firmFilter,
            'month_state' => $monthState,
            'pending_approvals' => $pendingCheck,
            'submitted_attendance_rows' => $submittedAttendanceRows,
            'rows' => $salaryRows,
            'total_net_payable' => round($totalNetPayable, 2),
            'recalculation_alerts' => $recalcAlerts,
            'recalculation_history' => $recalcHistory,
        ]);
    }

    public function attendanceMeta(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
        }

        SalaryStructure::ensureDefaults();

        $firms = Firm::orderBy('name')->get(['id', 'name']);
        $employees = Employee::attendanceEligible()->with(['firm:id,name', 'shift:id,name,start_time,end_time', 'salaryStructure:id,code,name'])
            ->orderBy('emp_code')
            ->get(['id', 'emp_code', 'name', 'designation', 'department', 'firm_id', 'shift_id', 'salary', 'salary_structure_id']);
        $submittedMonths = PayrollMonth::where('attendance_submitted', true)
            ->orderByDesc('month')
            ->get(['month', 'attendance_submitted_at', 'payroll_run', 'finalized', 'submitted_firm_ids', 'submitted_employee_ids']);

        return response()->json([
            'status' => 'success',
            'firms' => $firms,
            'employees' => $employees,
            'submitted_months' => $submittedMonths,
        ]);
    }

    public function previewAttendance(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
        }

        $request->validate([
            'month' => ['required', 'string', 'regex:/^\d{4}-\d{2}$/'],
            'firm_ids' => 'nullable|array',
            'firm_ids.*' => 'integer|exists:firms,id',
            'employee_ids' => 'required|array|min:1',
            'employee_ids.*' => 'integer|exists:employees,id',
        ]);

        $monthStr = $request->month;
        $mState = $this->payrollService->getMonthState($monthStr);
        if ($mState->attendance_submitted) {
            return response()->json([
                'status' => 'error',
                'message' => "Attendance for {$monthStr} has already been submitted. Attendance can only be submitted once per month.",
            ], 422);
        }

        $rows = $this->payrollService->calculateAttendancePreview(
            $monthStr,
            $request->input('firm_ids', []),
            $request->input('employee_ids', [])
        );

        return response()->json([
            'status' => 'success',
            'month' => $monthStr,
            'rows' => $rows,
        ]);
    }

    public function saveAttendance(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
        }

        $request->validate([
            'month' => ['required', 'string', 'regex:/^\d{4}-\d{2}$/'],
            'firm_ids' => 'nullable|array',
            'firm_ids.*' => 'integer|exists:firms,id',
            'employee_ids' => 'required|array|min:1',
            'employee_ids.*' => 'integer|exists:employees,id',
        ]);

        try {
            $mState = $this->payrollService->saveAttendanceDraft(
                $request->month,
                $request->input('firm_ids', []),
                $request->input('employee_ids', [])
            );

            $this->auditService->log(
                'Payroll Attendance Saved',
                'Payroll',
                "Saved attendance draft for {$request->month} (" . count($mState->submitted_employee_ids ?? []) . " employees) for review.",
                $user,
                null,
                ['month' => $request->month, 'employee_ids' => $mState->submitted_employee_ids],
                $request->ip()
            );

            return response()->json([
                'status' => 'success',
                'message' => "Attendance saved for {$request->month}. Review details before final submit.",
                'month_state' => $mState,
            ]);
        } catch (\Throwable $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 422);
        }
    }

    public function submitAttendance(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
        }

        $request->validate([
            'month' => ['required', 'string', 'regex:/^\d{4}-\d{2}$/'],
            'firm_ids' => 'nullable|array',
            'firm_ids.*' => 'integer|exists:firms,id',
            'employee_ids' => 'nullable|array',
            'employee_ids.*' => 'integer|exists:employees,id',
        ]);
        $monthStr = $request->month;
        $firmIds = $request->input('firm_ids', []);
        $employeeIds = $request->input('employee_ids', []);
        $existingState = $this->payrollService->getMonthState($monthStr);
        if (empty($employeeIds) && !$existingState->attendance_saved) {
            $employeeIds = !empty($firmIds)
                ? Employee::attendanceEligible()->whereIn('firm_id', $firmIds)->pluck('id')->all()
                : Employee::attendanceEligible()->pluck('id')->all();
        }

        try {
            $mState = $this->payrollService->submitAttendance($monthStr, $firmIds, $employeeIds);
            $this->auditService->log(
                'Payroll Attendance Submitted',
                'Payroll',
                "Submitted monthly attendance for payroll month {$monthStr} (" . count($mState->submitted_employee_ids ?? []) . " employees).",
                $user,
                null,
                [
                    'month' => $monthStr,
                    'firm_ids' => $firmIds,
                    'employee_ids' => $mState->submitted_employee_ids,
                ],
                $request->ip()
            );

            return response()->json([
                'status' => 'success',
                'message' => "Attendance submitted for {$monthStr}.",
                'month_state' => $mState,
            ]);
        } catch (\Throwable $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 422);
        }
    }

    public function reopenAttendance(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user || !$user->isAdmin()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action. Restricted to Administrators.'], 403);
        }

        $request->validate([
            'month' => ['required', 'string', 'regex:/^\d{4}-\d{2}$/'],
        ]);
        $monthStr = $request->month;

        try {
            $mState = $this->payrollService->reopenAttendance($monthStr);
            $this->auditService->log(
                'Payroll Attendance Reopened',
                'Payroll',
                "Reopened submitted attendance for payroll month {$monthStr} so selection can be edited.",
                $user,
                null,
                ['month' => $monthStr],
                $request->ip()
            );

            return response()->json([
                'status' => 'success',
                'message' => "Submitted attendance reopened for {$monthStr}. You can now edit and re-submit.",
                'month_state' => $mState,
            ]);
        } catch (\Throwable $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 422);
        }
    }

    public function includeAllEmployees(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user || !$user->isAdmin()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action. Restricted to Administrators.'], 403);
        }

        $request->validate([
            'month' => ['required', 'string', 'regex:/^\d{4}-\d{2}$/'],
        ]);
        $monthStr = $request->month;

        try {
            $mState = $this->payrollService->includeAllActiveEmployees($monthStr);
            $this->auditService->log(
                'Payroll Attendance Included All Employees',
                'Payroll',
                "Included all active employees (" . count($mState->submitted_employee_ids ?? []) . ") for {$monthStr}.",
                $user,
                null,
                ['month' => $monthStr, 'employee_ids' => $mState->submitted_employee_ids],
                $request->ip()
            );

            return response()->json([
                'status' => 'success',
                'message' => "Loaded all " . count($mState->submitted_employee_ids ?? []) . " active employee(s) for {$monthStr}.",
                'month_state' => $mState,
            ]);
        } catch (\Throwable $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 422);
        }
    }

    public function runPayroll(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
        }

        $request->validate(['month' => 'required|string']);
        $monthStr = $request->month;

        try {
            $res = $this->payrollService->executePayrollRun($monthStr);
            $this->auditService->log(
                'Payroll Run Executed',
                'Payroll',
                "Executed payroll run for {$monthStr} ({$res['items_count']} employees, Total Net: ₹" . number_format($res['total_net_payable'], 2) . ").",
                $user,
                null,
                $res,
                $request->ip()
            );

            return response()->json([
                'status' => 'success',
                'message' => "Payroll executed for {$monthStr}.",
                'data' => $res,
            ]);
        } catch (\Throwable $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 422);
        }
    }

    public function finalizeMonth(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
        }

        $request->validate(['month' => 'required|string']);
        $monthStr = $request->month;

        try {
            $mState = $this->payrollService->finalizeMonth($monthStr);
            $this->auditService->log(
                'Payroll Finalized',
                'Payroll',
                "Finalized and locked payroll month {$monthStr}.",
                $user,
                null,
                ['month' => $monthStr],
                $request->ip()
            );

            $paidEmployees = PayrollItem::with('employee.user')
                ->where('payroll_month_id', $mState->id)
                ->get();
            foreach ($paidEmployees as $item) {
                if ($item->employee?->user) {
                    $this->notificationService->notifyUser(
                        $item->employee->user,
                        'payroll',
                        "Payslip Published ({$monthStr})",
                        "Your payslip for {$monthStr} is now finalized and available for download.",
                        '/payroll',
                        ['month' => $monthStr, 'payroll_item_id' => $item->id]
                    );
                }
            }

            return response()->json([
                'status' => 'success',
                'message' => "Payroll month {$monthStr} finalized and locked.",
                'month_state' => $mState,
            ]);
        } catch (\Throwable $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 422);
        }
    }

    public function reopenMonth(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user || !$user->isAdmin()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action. Restricted to Administrators.'], 403);
        }

        $request->validate(['month' => 'required|string']);
        $monthStr = $request->month;

        $mState = $this->payrollService->reopenMonth($monthStr);
        $this->auditService->log(
            'Payroll Reopened',
            'Payroll',
            "Reopened locked payroll month {$monthStr}.",
            $user,
            null,
            ['month' => $monthStr],
            $request->ip()
        );

        return response()->json([
            'status' => 'success',
            'message' => "Payroll month {$monthStr} reopened.",
            'month_state' => $mState,
        ]);
    }

    // --- INDIAN STATUTORY SALARY STRUCTURES & ASSIGNMENT ---

    public function structures(Request $request): JsonResponse
    {
        SalaryStructure::ensureDefaults();

        $structures = SalaryStructure::withCount('employees')
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get();

        $defaultStructure = $structures->firstWhere('is_default', true) ?: $structures->first();

        $employees = Employee::active()->with(['firm:id,name', 'salaryStructure:id,code,name'])
            ->orderBy('emp_code')
            ->get(['id', 'emp_code', 'name', 'department', 'designation', 'firm_id', 'salary', 'salary_structure_id', 'salary_structure_disabled', 'custom_salary_structure']);

        return response()->json([
            'status' => 'success',
            'structures' => $structures,
            'default_structure_id' => $defaultStructure?->id,
            'employees' => $employees,
        ]);
    }

    public function storeStructure(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user || !$user->canManageHr()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action. Admin or HR access required.'], 403);
        }

        $validated = $request->validate([
            'code' => 'nullable|string|max:60|unique:salary_structures,code',
            'name' => 'required|string|max:120',
            'description' => 'nullable|string|max:500',
            'is_default' => 'nullable|boolean',
            'rules' => 'nullable|array',
            'rules.*' => 'string|max:255',
            'components' => 'required|array|min:1',
            'components.*.name' => 'required|string|max:80',
            'components.*.type' => 'required|in:earning,deduction',
            'components.*.formula' => 'required|string|max:200',
            'components.*.rule_note' => 'nullable|string|max:120',
        ]);

        $testScope = [
            'BASE' => 30000, 'BASIC' => 30000, 'HRA' => 0, 'TOTAL_DAYS' => 30,
            'WORKING_DAYS' => 25, 'WORKED_DAYS' => 25, 'LWP_DAYS' => 0, 'ABSENT_DAYS' => 0,
            'HALF_DAYS' => 0, 'LATE_MINS' => 10, 'EARLY_MINS' => 0, 'OT_MINS' => 60,
            'SHIFT_MINS' => 540, 'PER_MINUTE_SALARY' => 30000 / 43200, 'OT_MULTIPLIER' => 1.5, 'GROSS' => 30000,
        ];
        $compScope = [];
        foreach ($validated['components'] as $c) {
            try {
                $val = $this->payrollService->evaluateFormulaSafe($c['formula'], array_merge($testScope, $compScope));
                $varName = strtoupper(preg_replace('/\s+/', '_', trim($c['name'])));
                $compScope[$varName] = $val;
            } catch (\Throwable $e) {
                return response()->json([
                    'status' => 'error',
                    'message' => "Invalid formula for '{$c['name']}': " . $e->getMessage(),
                ], 422);
            }
        }

        $code = !empty($validated['code'])
            ? strtoupper(preg_replace('/[^A-Za-z0-9_-]+/', '-', trim($validated['code'])))
            : 'CUSTOM-' . strtoupper(substr(uniqid(), -6));

        $isDefault = (bool) ($validated['is_default'] ?? false);
        if ($isDefault) {
            SalaryStructure::query()->update(['is_default' => false]);
        }

        $structure = SalaryStructure::create([
            'code' => $code,
            'name' => $validated['name'],
            'description' => $validated['description'] ?? 'Custom salary structure configured for payroll calculation.',
            'is_default' => $isDefault,
            'is_statutory' => false,
            'rules' => $validated['rules'] ?? ['Custom company salary structure'],
            'components' => array_values($validated['components']),
        ]);

        $this->auditService->log(
            'Salary Structure Created',
            'Payroll',
            "Created custom salary structure '{$structure->name}' ({$structure->code}).",
            $user,
            null,
            ['structure_id' => $structure->id],
            $request->ip()
        );

        return response()->json([
            'status' => 'success',
            'message' => "Custom salary structure '{$structure->name}' created.",
            'structure' => $structure,
        ], 201);
    }

    public function assignStructure(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user || !$user->canManageHr()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action. Admin or HR access required.'], 403);
        }

        $mode = $request->input('mode', 'preset');

        $request->validate([
            'mode' => 'nullable|in:preset,disabled,custom',
            'structure_id' => 'required_if:mode,preset|nullable|integer|exists:salary_structures,id',
            'employee_ids' => 'required|array|min:1',
            'employee_ids.*' => 'integer|exists:employees,id',
            'custom_structure' => 'required_if:mode,custom|nullable|array',
            'custom_structure.name' => 'required_if:mode,custom|string|max:120',
            'custom_structure.components' => 'required_if:mode,custom|array|min:1',
            'custom_structure.components.*.name' => 'required|string|max:80',
            'custom_structure.components.*.type' => 'required|in:earning,deduction',
            'custom_structure.components.*.formula' => 'required|string|max:200',
        ]);

        $empIds = array_values(array_unique(array_map('intval', $request->employee_ids)));

        if ($mode === 'disabled') {
            Employee::whereIn('id', $empIds)->update([
                'salary_structure_disabled' => true,
                'salary_structure_id' => null,
                'custom_salary_structure' => null,
            ]);

            $this->auditService->log(
                'Salary Structure Disabled',
                'Payroll',
                "Disabled statutory salary structure (Flat Base) for " . count($empIds) . " employee(s).",
                $user,
                null,
                ['mode' => 'disabled', 'employee_ids' => $empIds],
                $request->ip()
            );

            return response()->json([
                'status' => 'success',
                'message' => "Disabled salary structure for " . count($empIds) . " selected employee(s).",
                'employee_ids' => $empIds,
            ]);
        }

        if ($mode === 'custom') {
            $custom = $request->input('custom_structure');
            $testScope = [
                'BASE' => 30000, 'BASIC' => 15000, 'HRA' => 6000, 'TOTAL_DAYS' => 30,
                'WORKING_DAYS' => 25, 'WORKED_DAYS' => 25, 'LWP_DAYS' => 0, 'ABSENT_DAYS' => 0,
                'HALF_DAYS' => 0, 'LATE_MINS' => 10, 'EARLY_MINS' => 0, 'OT_MINS' => 60,
                'SHIFT_MINS' => 540, 'PER_MINUTE_SALARY' => 30000 / 43200, 'OT_MULTIPLIER' => 1.5, 'GROSS' => 30000,
            ];
            $compScope = [];
            foreach ($custom['components'] as $c) {
                try {
                    $val = $this->payrollService->evaluateFormulaSafe($c['formula'], array_merge($testScope, $compScope));
                    $varName = strtoupper(preg_replace('/\s+/', '_', trim($c['name'])));
                    $compScope[$varName] = $val;
                } catch (\Throwable $e) {
                    return response()->json([
                        'status' => 'error',
                        'message' => "Invalid formula for '{$c['name']}': " . $e->getMessage(),
                    ], 422);
                }
            }

            Employee::whereIn('id', $empIds)->update([
                'salary_structure_disabled' => false,
                'salary_structure_id' => null,
                'custom_salary_structure' => json_encode($custom),
            ]);

            $this->auditService->log(
                'Custom Salary Structure Assigned',
                'Payroll',
                "Applied custom salary structure '{$custom['name']}' to " . count($empIds) . " employee(s).",
                $user,
                null,
                ['mode' => 'custom', 'name' => $custom['name'], 'employee_ids' => $empIds],
                $request->ip()
            );

            return response()->json([
                'status' => 'success',
                'message' => "Applied custom structure '{$custom['name']}' to " . count($empIds) . " employee(s).",
                'employee_ids' => $empIds,
            ]);
        }

        $structure = SalaryStructure::findOrFail($request->structure_id);

        Employee::whereIn('id', $empIds)->update([
            'salary_structure_disabled' => false,
            'custom_salary_structure' => null,
            'salary_structure_id' => $structure->id,
        ]);

        $this->auditService->log(
            'Salary Structure Assigned',
            'Payroll',
            "Assigned salary structure '{$structure->name}' ({$structure->code}) to " . count($empIds) . " employee(s).",
            $user,
            null,
            ['structure_id' => $structure->id, 'employee_ids' => $empIds],
            $request->ip()
        );

        return response()->json([
            'status' => 'success',
            'message' => "Applied '{$structure->name}' to " . count($empIds) . " selected employee(s).",
            'structure' => $structure,
            'employee_ids' => $empIds,
        ]);
    }

    // --- SALARY COMPONENTS ---

    public function components(): JsonResponse
    {
        $components = SalaryComponent::orderBy('order_index')->get();
        return response()->json(['status' => 'success', 'data' => $components]);
    }

    public function saveComponent(Request $request, $id = null): JsonResponse
    {
        $user = $request->user();
        if (!$user || !$user->isAdmin()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action. Restricted to Administrators.'], 403);
        }

        $request->validate([
            'name' => 'required|string',
            'type' => 'required|in:earning,deduction',
            'formula' => 'required|string',
            'applies_to' => 'nullable|string',
        ]);

        // Validate formula with sample scope
        $testScope = [
            'BASE' => 30000,
            'TOTAL_DAYS' => 30,
            'WORKING_DAYS' => 25,
            'WORKED_DAYS' => 25,
            'LWP_DAYS' => 0,
            'ABSENT_DAYS' => 0,
            'HALF_DAYS' => 0,
            'LATE_MINS' => 10,
            'EARLY_MINS' => 0,
            'OT_MINS' => 60,
            'SHIFT_MINS' => 540,
            'PER_MINUTE_SALARY' => 30000 / 43200,
            'OT_MULTIPLIER' => 1.5,
            'GROSS' => 30000,
            'BASIC' => 15000,
            'HRA' => 6000,
            'SPECIAL_ALLOWANCE' => 9000,
        ];

        try {
            $this->payrollService->evaluateFormulaSafe($request->formula, $testScope);
        } catch (\Throwable $e) {
            return response()->json(['status' => 'error', 'message' => 'Formula validation failed: ' . $e->getMessage()], 422);
        }

        if ($id) {
            $comp = SalaryComponent::findOrFail($id);
            $before = $comp->toArray();
            $comp->update([
                'name' => $request->name,
                'type' => $request->type,
                'formula' => $request->formula,
                'applies_to' => $request->input('applies_to', 'all'),
            ]);

            $this->auditService->log(
                'Salary Component Updated',
                'Payroll',
                "Updated component '{$comp->name}' (Formula: {$comp->formula}).",
                $user,
                $before,
                $comp->toArray(),
                $request->ip()
            );

            return response()->json(['status' => 'success', 'message' => 'Component updated.', 'data' => $comp]);
        }

        $nextOrder = SalaryComponent::max('order_index') + 1;
        $comp = SalaryComponent::create([
            'name' => $request->name,
            'type' => $request->type,
            'formula' => $request->formula,
            'applies_to' => $request->input('applies_to', 'all'),
            'order_index' => $nextOrder,
            'is_active' => true,
        ]);

        $this->auditService->log(
            'Salary Component Added',
            'Payroll',
            "Added salary component '{$comp->name}' (Formula: {$comp->formula}).",
            $user,
            null,
            $comp->toArray(),
            $request->ip()
        );

        return response()->json(['status' => 'success', 'message' => 'Component added.', 'data' => $comp], 201);
    }

    public function deleteComponent(Request $request, $id): JsonResponse
    {
        $user = $request->user();
        if (!$user || !$user->isAdmin()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action. Restricted to Administrators.'], 403);
        }

        $comp = SalaryComponent::findOrFail($id);
        $name = $comp->name;
        $before = $comp->toArray();
        $comp->delete();

        $this->auditService->log(
            'Salary Component Removed',
            'Payroll',
            "Deleted component '{$name}'.",
            $user,
            $before,
            null,
            $request->ip()
        );

        return response()->json(['status' => 'success', 'message' => 'Component removed.']);
    }

    // --- ADHOC PAYROLL ADDITIONS & DEDUCTIONS ---

    public function listAdhoc(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user || $user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
        }

        $monthStr = $request->query('month', now()->format('Y-m'));
        $firm = $request->query('firm', 'all');

        if (!Schema::hasTable('payroll_adhoc_adjustments')) {
            return response()->json(['status' => 'success', 'month' => $monthStr, 'data' => []]);
        }

        $query = PayrollAdhocAdjustment::with(['employee.firm:id,name', 'creator:id,name', 'authorizer:id,name'])
            ->where('month', $monthStr)
            ->orderByDesc('id');

        if ($request->filled('employee_ids')) {
            $rawIds = $request->query('employee_ids');
            $empIds = is_array($rawIds)
                ? array_values(array_filter(array_map('intval', $rawIds)))
                : array_values(array_filter(array_map('intval', explode(',', (string) $rawIds))));
            if (!empty($empIds)) {
                $query->whereIn('employee_id', $empIds);
            }
        }

        if ($firm && $firm !== 'all') {
            $query->whereHas('employee.firm', fn ($q) => $q->where('name', $firm));
        }
        if (!$user->isSuperAdmin() && $user->employee?->firm_id) {
            $firmId = $user->employee->firm_id;
            $query->whereHas('employee', fn ($q) => $q->where('firm_id', $firmId));
        }

        $items = $query->get();

        return response()->json([
            'status' => 'success',
            'month' => $monthStr,
            'data' => $items,
        ]);
    }

    public function storeAdhoc(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user || $user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action. Restricted to Super Admin and HR.'], 403);
        }

        $request->validate([
            'employee_id' => 'required|integer|exists:employees,id',
            'month' => ['required', 'string', 'regex:/^\d{4}-\d{2}$/'],
            'type' => 'required|in:addition,deduction',
            'reason' => 'required|string|max:160',
            'amount' => 'required|numeric|min:0.01|max:9999999',
            'notes' => 'nullable|string|max:500',
        ]);

        $monthStr = $request->string('month')->toString();
        $mState = $this->payrollService->getMonthState($monthStr);
        if ($mState->locked) {
            return response()->json([
                'status' => 'error',
                'message' => "Payroll month {$monthStr} is finalized and locked. Reopen the month to edit adhoc entries.",
            ], 422);
        }

        $emp = Employee::findOrFail($request->integer('employee_id'));
        if (!$user->isSuperAdmin() && $user->employee?->firm_id && $emp->firm_id !== $user->employee->firm_id) {
            return response()->json(['status' => 'error', 'message' => 'Cannot modify adhoc payroll entries for another firm.'], 403);
        }

        $adj = PayrollAdhocAdjustment::create([
            'employee_id' => $emp->id,
            'month' => $monthStr,
            'type' => $request->string('type')->toString(),
            'reason' => trim($request->string('reason')->toString()),
            'amount' => round((float) $request->input('amount'), 2),
            'notes' => $request->input('notes') ? trim((string) $request->input('notes')) : null,
            'created_by' => $user->id,
        ]);

        // If payroll run already exists (not finalized), sync PayrollItem immediately so salary slips stay accurate
        if ($mState->payroll_run && !$mState->locked) {
            $this->payrollService->executePayrollRun($monthStr);
        }

        $sign = $adj->type === 'addition' ? '+' : '-';
        $this->auditService->log(
            'Payroll Adhoc Adjustment Added',
            'Payroll',
            "Added {$adj->type} ({$sign}₹{$adj->amount}) for {$emp->name} ({$monthStr}) — Reason: {$adj->reason}.",
            $user,
            null,
            $adj->toArray(),
            $request->ip()
        );

        return response()->json([
            'status' => 'success',
            'message' => "Adhoc {$adj->type} saved for {$emp->name} ({$adj->reason}).",
            'data' => $adj->load(['employee.firm:id,name', 'creator:id,name']),
        ], 201);
    }

    public function deleteAdhoc(Request $request, $id): JsonResponse
    {
        $user = $request->user();
        if (!$user || $user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action. Restricted to Super Admin and HR.'], 403);
        }

        $adj = PayrollAdhocAdjustment::with('employee')->findOrFail($id);
        $mState = $this->payrollService->getMonthState($adj->month);
        if ($mState->locked) {
            return response()->json([
                'status' => 'error',
                'message' => "Payroll month {$adj->month} is finalized and locked. Reopen the month to delete adhoc entries.",
            ], 422);
        }
        if (!$user->isSuperAdmin() && $user->employee?->firm_id && $adj->employee?->firm_id !== $user->employee->firm_id) {
            return response()->json(['status' => 'error', 'message' => 'Cannot remove adhoc entries for another firm.'], 403);
        }

        $monthStr = $adj->month;
        $before = $adj->toArray();
        $empName = $adj->employee?->name ?? 'Employee';
        $reason = $adj->reason;
        $adj->delete();

        if ($mState->payroll_run && !$mState->locked) {
            $this->payrollService->executePayrollRun($monthStr);
        }

        $this->auditService->log(
            'Payroll Adhoc Adjustment Removed',
            'Payroll',
            "Removed adhoc {$before['type']} (₹{$before['amount']}) for {$empName} ({$monthStr}) — Reason: {$reason}.",
            $user,
            $before,
            null,
            $request->ip()
        );

        return response()->json(['status' => 'success', 'message' => 'Adhoc adjustment removed.']);
    }

    // --- POLICY-DRIVEN SALARY RECALCULATION & ARREARS AUTHORIZATION ---

    public function recalculationAlerts(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user || $user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
        }

        if (!Schema::hasTable('payroll_recalculation_logs')) {
            return response()->json(['status' => 'success', 'alerts' => [], 'history' => []]);
        }

        $monthStr = $request->query('month');
        $statusFilter = $request->query('status', 'pending');

        $query = PayrollRecalculationLog::with([
            'employee:id,emp_code,name,department,firm_id',
            'policy:id,name',
            'policyVersion:id,version_number,effective_from',
            'recalculatedByUser:id,name',
            'adhocAdjustment:id,month,type,amount,status',
        ])->orderByDesc('id');

        if ($monthStr) {
            $query->where('month', $monthStr);
        }
        if ($statusFilter && $statusFilter !== 'all') {
            $query->where('status', $statusFilter);
        }
        if (!$user->isSuperAdmin() && $user->employee?->firm_id) {
            $firmId = $user->employee->firm_id;
            $query->whereHas('employee', fn ($q) => $q->where('firm_id', $firmId));
        }

        return response()->json([
            'status' => 'success',
            'alerts' => $query->get(),
        ]);
    }

    public function recalculateAffected(Request $request, PolicyVersioningService $versioningService): JsonResponse
    {
        $user = $request->user();
        if (!$user || !$user->isAdmin()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized action. Salary recalculation is restricted to Administrators and Super Admins.',
            ], 403);
        }

        $request->validate([
            'month' => ['required', 'string', 'regex:/^\d{4}-\d{2}$/'],
            'employee_ids' => 'nullable|array',
            'employee_ids.*' => 'integer|exists:employees,id',
            'arrears_month' => ['nullable', 'string', 'regex:/^\d{4}-\d{2}$/'],
            'notes' => 'nullable|string|max:500',
        ]);

        try {
            $res = $versioningService->recalculatePayroll(
                $request->string('month')->toString(),
                $request->input('employee_ids', []),
                $user,
                $request->input('arrears_month'),
                $request->input('notes'),
                $request->ip()
            );

            $msg = $res['mode'] === 'arrears'
                ? "Finalized salary preserved. Generated {$res['arrears_count']} arrears adjustment(s) for {$res['arrears_month']} awaiting authorization."
                : "Recalculated {$res['recalculated_count']} employee salary record(s) for {$request->month}.";

            return response()->json([
                'status' => 'success',
                'message' => $msg,
                'data' => $res,
            ]);
        } catch (AuthorizationException $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 403);
        }
    }

    public function authorizeArrears(Request $request, int $id, PolicyVersioningService $versioningService): JsonResponse
    {
        $user = $request->user();
        if (!$user || !$user->isAdmin()) {
            return response()->json(['status' => 'error', 'message' => 'Restricted to Administrators and Super Admins.'], 403);
        }

        $log = PayrollRecalculationLog::findOrFail($id);
        if (!$log->adhoc_adjustment_id) {
            return response()->json(['status' => 'error', 'message' => 'No arrears adjustment linked to this recalculation log.'], 422);
        }

        $decision = $request->input('decision', 'approve') === 'reject' ? 'reject' : 'approve';
        try {
            $adj = $versioningService->authorizeArrears($log->adhoc_adjustment_id, $user, $decision, $request->ip());
            return response()->json([
                'status' => 'success',
                'message' => $decision === 'approve' ? 'Policy arrears authorized.' : 'Policy arrears rejected.',
                'data' => $adj,
            ]);
        } catch (AuthorizationException $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 403);
        }
    }

    public function authorizeAdhoc(Request $request, int $id, PolicyVersioningService $versioningService): JsonResponse
    {
        $user = $request->user();
        if (!$user || !$user->isAdmin()) {
            return response()->json(['status' => 'error', 'message' => 'Restricted to Administrators and Super Admins.'], 403);
        }

        $decision = $request->input('decision', 'approve') === 'reject' ? 'reject' : 'approve';
        try {
            $adj = $versioningService->authorizeArrears($id, $user, $decision, $request->ip());
            return response()->json([
                'status' => 'success',
                'message' => $decision === 'approve' ? 'Adjustment authorized and applied.' : 'Adjustment rejected.',
                'data' => $adj,
            ]);
        } catch (AuthorizationException $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 403);
        }
    }
}
