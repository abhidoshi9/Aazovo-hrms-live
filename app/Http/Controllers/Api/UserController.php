<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\EmployeeDeviceMapping;
use App\Models\Firm;
use App\Models\Policy;
use App\Models\Shift;
use App\Models\User;
use App\Services\AazovoApiUserImportService;
use App\Services\AttendanceService;
use App\Services\AuditService;
use App\Services\PayrollService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    protected AuditService $auditService;
    protected AttendanceService $attendanceService;
    protected PayrollService $payrollService;

    public function __construct(
        AuditService $auditService,
        AttendanceService $attendanceService,
        PayrollService $payrollService
    ) {
        $this->auditService = $auditService;
        $this->attendanceService = $attendanceService;
        $this->payrollService = $payrollService;
    }

    private function authorizeHrAccess(?User $authUser): ?JsonResponse
    {
        if (!$authUser || !$authUser->canManageHr()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized. Admin or HR access required.'], 403);
        }
        return null;
    }

    private function guardHrTargetPrivilege(User $authUser, User $targetUser, ?string $newRole = null): ?JsonResponse
    {
        if ($authUser->isHr()) {
            if (!$targetUser->isEmployee() && $targetUser->id !== $authUser->id) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'HR role can only manage employee accounts. Administrative and HR accounts are protected.',
                ], 403);
            }
            if ($targetUser->id === $authUser->id && $newRole && $newRole !== $authUser->role) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'You cannot modify your own role.',
                ], 403);
            }
            if ($newRole && $targetUser->id !== $authUser->id && !in_array($newRole, ['employee', 'staff'])) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'HR role can only assign employee access level.',
                ], 403);
            }
        }
        return null;
    }

    /**
     * List all users with search, filtering, and stats.
     */
    public function index(Request $request): JsonResponse
    {
        $authUser = $request->user();
        if ($err = $this->authorizeHrAccess($authUser)) {
            return $err;
        }

        $search = $request->query('search');
        $roleFilter = $request->query('role');
        $deptFilter = $request->query('department');
        $statusFilter = $request->query('status');
        $sortBy = (string) $request->query('sort_by', 'active_first');
        $sortDir = strtolower((string) $request->query('sort_dir', 'asc')) === 'desc' ? 'desc' : 'asc';
        $perPage = (int) $request->query('per_page', 10);

        $query = User::with(['employee.firm', 'employee.shift', 'employee.policy', 'employee.salaryStructure', 'employee.deviceMappings']);

        if (!empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('users.name', 'like', "%{$search}%")
                  ->orWhere('users.email', 'like', "%{$search}%")
                  ->orWhere('users.phone', 'like', "%{$search}%")
                  ->orWhereHas('employee', function ($empQ) use ($search) {
                      $empQ->where('emp_code', 'like', "%{$search}%")
                           ->orWhere('designation', 'like', "%{$search}%")
                           ->orWhere('department', 'like', "%{$search}%")
                           ->orWhere('mobile_number', 'like', "%{$search}%");
                  });
            });
        }

        if (!empty($roleFilter) && $roleFilter !== 'all') {
            $query->where('users.role', $roleFilter);
        }

        if (!empty($statusFilter) && $statusFilter !== 'all') {
            $isActive = $statusFilter === 'active';
            $query->where('users.is_active', $isActive);
        }

        if (!empty($deptFilter) && $deptFilter !== 'all') {
            $query->whereHas('employee', function ($q) use ($deptFilter) {
                $q->where('department', $deptFilter);
            });
        }

        match ($sortBy) {
            'newest' => $query->orderByDesc('users.id'),
            'oldest' => $query->orderBy('users.id', 'asc'),
            'name_asc' => $query->orderBy('users.name', 'asc'),
            'name_desc' => $query->orderByDesc('users.name'),
            'name' => $query->orderBy('users.name', $sortDir),
            'emp_code_asc', 'emp_code_desc', 'emp_code' => $query
                ->leftJoin('employees as sort_emp', 'sort_emp.user_id', '=', 'users.id')
                ->select('users.*')
                ->orderBy('sort_emp.emp_code', $sortBy === 'emp_code_desc' ? 'desc' : ($sortBy === 'emp_code_asc' ? 'asc' : $sortDir))
                ->orderBy('users.name', 'asc'),
            'department_asc', 'department_desc', 'department' => $query
                ->leftJoin('employees as sort_emp', 'sort_emp.user_id', '=', 'users.id')
                ->select('users.*')
                ->orderBy('sort_emp.department', $sortBy === 'department_desc' ? 'desc' : ($sortBy === 'department_asc' ? 'asc' : $sortDir))
                ->orderBy('users.name', 'asc'),
            'role' => $query->orderBy('users.role', $sortDir)->orderBy('users.name', 'asc'),
            'inactive_first' => $query->orderBy('users.is_active', 'asc')->orderByDesc('users.id'),
            'status' => $query->orderBy('users.is_active', $sortDir === 'asc' ? 'desc' : 'asc')->orderByDesc('users.id'),
            'last_login' => $query->orderByDesc('users.last_login_at')->orderByDesc('users.id'),
            default => $query->orderByDesc('users.is_active')->orderByDesc('users.id'),
        };

        $users = $query->paginate($perPage);

        if ($authUser->canManageHr()) {
            foreach ($users->items() as $u) {
                $u->structured_salary = $u->employee
                    ? $this->payrollService->getEmployeeStructuredBreakdown($u->employee)
                    : null;
            }
        }

        // Calculate KPI summary stats
        $totalUsers = User::count();
        $activeUsers = User::where('is_active', true)->count();
        $inactiveUsers = User::where('is_active', false)->count();
        $adminUsers = User::whereIn('role', ['admin', 'super_admin'])->count();
        $hrUsers = User::where('role', 'hr')->count();
        $employeeUsers = User::whereIn('role', ['employee', 'staff'])->count();

        // Get unique departments for filter dropdown
        $departments = Employee::distinct()->whereNotNull('department')->pluck('department')->filter()->values();

        return response()->json([
            'success' => true,
            'status' => 'success',
            'users' => $users->items(),
            'data' => $users->items(),
            'pagination' => [
                'current_page' => $users->currentPage(),
                'last_page' => $users->lastPage(),
                'per_page' => $users->perPage(),
                'total' => $users->total(),
            ],
            'stats' => [
                'total' => $totalUsers,
                'active' => $activeUsers,
                'inactive' => $inactiveUsers,
                'admins' => $adminUsers,
                'hr' => $hrUsers,
                'employees' => $employeeUsers,
            ],
            'departments' => $departments,
        ]);
    }

    /**
     * Get details of a single user and employee profile.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $authUser = $request->user();
        if ($err = $this->authorizeHrAccess($authUser)) {
            return $err;
        }

        $user = User::with(['employee.firm', 'employee.shift', 'employee.policy', 'employee.salaryStructure', 'employee.deviceMappings'])->findOrFail($id);
        if ($authUser->canManageHr()) {
            $user->structured_salary = $user->employee
                ? $this->payrollService->getEmployeeStructuredBreakdown($user->employee)
                : null;
        }

        return response()->json([
            'status' => 'success',
            'data' => $user,
        ]);
    }

    /**
     * Create and onboard a new User & Employee.
     */
    public function store(Request $request): JsonResponse
    {
        $authUser = $request->user();
        if ($err = $this->authorizeHrAccess($authUser)) {
            return $err;
        }

        $request->validate(array_merge([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users,email',
            'phone' => 'nullable|string|max:30',
            'role' => ['required', Rule::in(['super_admin', 'admin', 'hr', 'employee', 'staff'])],
            'password' => 'required|string|min:8',

            // Employment onboarding fields
            'emp_code' => 'required|string|max:50|unique:employees,emp_code',
            'designation' => 'required|string|max:255',
            'department' => 'required|string|max:255',
            'location' => 'nullable|string|max:255',
            'firm_id' => 'nullable|exists:firms,id',
            'salary' => 'nullable|numeric|min:0',
            'joining_date' => 'nullable|date',
            'manager' => 'nullable|string|max:255',
            'geo_enabled' => 'nullable|boolean',
            'policy_id' => 'nullable|exists:policies,id',
            'shift_id' => 'nullable|exists:shifts,id',
            'zkt_device_code' => 'nullable|string|max:60',
            'zkt_device_employee_id' => 'nullable|string|max:100',
        ], $this->extendedOnboardingRules()));

        if ($authUser->isHr() && !in_array($request->role, ['employee', 'staff'])) {
            return response()->json([
                'status' => 'error',
                'message' => 'HR role can only onboard employee accounts.',
            ], 403);
        }

        return DB::transaction(function () use ($request, $authUser) {
            $firmId = $request->firm_id ?: (Firm::first()?->id ?? Firm::firstOrCreate(
                ['name' => 'Aazovo Trade Innovation'],
                ['code' => 'ATI', 'location' => 'Ahmedabad']
            )->id);

            $resolvedPhone = $this->resolveCombinedPhone($request);
            $extendedFields = $this->extractExtendedEmployeeFields($request);

            $user = User::create([
                'name' => $request->name,
                'email' => $request->email,
                'phone' => $resolvedPhone,
                'avatar' => $request->input('avatar'),
                'password' => Hash::make($request->password),
                'role' => $request->role,
                'is_active' => true,
                'preferences' => [
                    'theme' => 'light',
                    'email_notifications' => true,
                    'in_app_notifications' => true,
                ],
            ]);

            $employee = Employee::create(array_merge([
                'emp_code' => strtoupper(trim($request->emp_code)),
                'user_id' => $user->id,
                'name' => $request->name,
                'phone' => $resolvedPhone,
                'designation' => $request->designation,
                'department' => $request->department,
                'location' => $request->input('location') ?: ($request->input('city') ?: 'Ahmedabad'),
                'firm_id' => $firmId,
                'salary' => (float) $request->input('salary', 30000),
                'joining_date' => $request->input('joining_date', now()->format('Y-m-d')),
                'manager' => $request->input('manager', 'Management'),
                'geo_enabled' => $request->boolean('geo_enabled', true),
                'policy_id' => $request->policy_id ?: (Policy::first()?->id),
                'shift_id' => $request->shift_id ?: (Shift::first()?->id),
                'source' => 'Web',
                'geo_status' => 'Inside fence',
            ], $extendedFields));

            if ($request->filled('zkt_device_employee_id')) {
                $zktDeviceCode = strtoupper(trim((string) ($request->input('zkt_device_code') ?: 'ZKT-MAIN')));
                $rawZktId = trim((string) $request->input('zkt_device_employee_id'));
                $zktDeviceEmpId = ltrim($rawZktId, '0') ?: $rawZktId;
                if ($zktDeviceEmpId !== '') {
                    EmployeeDeviceMapping::updateOrCreate(
                        [
                            'employee_id' => $employee->id,
                            'device_code' => $zktDeviceCode,
                        ],
                        [
                            'device_name' => 'Main Biometric',
                            'device_employee_id' => $zktDeviceEmpId,
                            'source_type' => 'ZKT Excel',
                            'is_active' => true,
                            'created_by' => $authUser->id,
                            'updated_by' => $authUser->id,
                        ]
                    );
                }
            }

            $this->auditService->log(
                'User Onboarded',
                'User Management',
                "Administrator {$authUser->name} onboarded {$user->name} ({$employee->emp_code}) with role '{$user->role}'.",
                $authUser,
                null,
                ['user_id' => $user->id, 'emp_code' => $employee->emp_code, 'role' => $user->role],
                $request->ip()
            );

            return response()->json([
                'success' => true,
                'status' => 'success',
                'message' => "Employee {$user->name} onboarded successfully.",
                'user' => $user->load(['employee.firm', 'employee.shift', 'employee.policy']),
                'data' => $user->load(['employee.firm', 'employee.shift', 'employee.policy']),
            ], 201);
        });
    }

    /**
     * Update an existing user and linked employee profile.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $authUser = $request->user();
        if ($err = $this->authorizeHrAccess($authUser)) {
            return $err;
        }

        $user = User::with('employee')->findOrFail($id);

        if ($err = $this->guardHrTargetPrivilege($authUser, $user, $request->role)) {
            return $err;
        }

        $request->validate(array_merge([
            'name' => 'required|string|max:255',
            'email' => "required|email|max:255|unique:users,email,{$id}",
            'phone' => 'nullable|string|max:30',
            'role' => ['required', Rule::in(['super_admin', 'admin', 'hr', 'employee', 'staff'])],
            'is_active' => 'boolean',

            // Employment details
            'emp_code' => ['nullable', 'string', 'max:50', Rule::unique('employees', 'emp_code')->ignore($user->employee?->id)],
            'designation' => 'nullable|string|max:255',
            'department' => 'nullable|string|max:255',
            'location' => 'nullable|string|max:255',
            'firm_id' => 'nullable|exists:firms,id',
            'salary' => 'nullable|numeric|min:0',
            'joining_date' => 'nullable|date',
            'manager' => 'nullable|string|max:255',
            'geo_enabled' => 'nullable|boolean',
            'policy_id' => 'nullable|exists:policies,id',
            'shift_id' => 'nullable|exists:shifts,id',
            'zkt_device_code' => 'nullable|string|max:60',
            'zkt_device_employee_id' => 'nullable|string|max:100',
        ], $this->extendedOnboardingRules()));

        // Security check: Prevent self-demotion
        if ($authUser->id === $user->id && $request->role !== $user->role && !$user->isAdmin()) {
            return response()->json([
                'status' => 'error',
                'message' => 'You cannot remove your own administrative role.',
            ], 422);
        }

        // Security check: Employee deactivation is disabled across HRMS
        if ($request->has('is_active') && !$request->boolean('is_active') && $user->is_active) {
            return response()->json([
                'status' => 'error',
                'message' => 'Employee deactivation is disabled. Employee records are permanently preserved.',
            ], 422);
        }

        // Security check: Employee ID is immutable once assigned
        $existingEmp = $user->employee;
        if ($existingEmp && filled($existingEmp->emp_code) && $request->filled('emp_code')) {
            $incomingCode = strtoupper(trim((string) $request->input('emp_code')));
            $lockedCode = strtoupper(trim((string) $existingEmp->emp_code));
            if ($incomingCode !== $lockedCode) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Employee ID is locked after creation or API import and cannot be edited.',
                    'errors' => [
                        'emp_code' => ['Employee ID cannot be edited once assigned.'],
                    ],
                ], 422);
            }
        }

        if ($existingEmp && $request->filled('zkt_device_employee_id')) {
            $zktDeviceCode = strtoupper(trim((string) ($request->input('zkt_device_code') ?: 'ZKT-MAIN')));
            $rawZktId = trim((string) $request->input('zkt_device_employee_id'));
            $zktDeviceEmpId = ltrim($rawZktId, '0') ?: $rawZktId;
            $conflict = EmployeeDeviceMapping::where('device_code', $zktDeviceCode)
                ->whereRaw('LOWER(device_employee_id) = ?', [mb_strtolower($zktDeviceEmpId)])
                ->where('employee_id', '!=', $existingEmp->id)
                ->with('employee')
                ->first();
            if ($conflict) {
                $ownerLabel = $conflict->employee
                    ? "{$conflict->employee->name} ({$conflict->employee->emp_code})"
                    : "Employee #{$conflict->employee_id}";
                return response()->json([
                    'status' => 'error',
                    'message' => "ZKT ID '{$zktDeviceEmpId}' on device '{$zktDeviceCode}' is already mapped to {$ownerLabel}.",
                ], 422);
            }
        }

        return DB::transaction(function () use ($request, $user, $authUser) {
            $resolvedPhone = $this->resolveCombinedPhone($request);

            $user->name = $request->name;
            $user->email = $request->email;
            $user->phone = $resolvedPhone;
            if ($request->has('avatar')) {
                $user->avatar = $request->input('avatar');
            }
            $user->role = $request->role;
            if ($request->has('is_active') && $request->boolean('is_active')) {
                $user->is_active = true;
            }
            $user->save();

            $emp = $user->employee ?: new Employee(['user_id' => $user->id]);
            if (!$emp->exists) {
                $firm = Firm::first() ?: Firm::firstOrCreate(
                    ['name' => 'Aazovo Trade Innovation'],
                    ['code' => 'ATI', 'location' => 'Ahmedabad']
                );
                $emp->emp_code = $request->filled('emp_code')
                    ? strtoupper(trim($request->emp_code))
                    : 'EMP-' . str_pad((string) ($user->id + 100), 3, '0', STR_PAD_LEFT);
                $emp->designation = $request->input('designation') ?: 'Staff';
                $emp->department = $request->input('department') ?: 'General';
                $emp->location = $request->input('location') ?: ($request->input('city') ?: 'Ahmedabad');
                $emp->firm_id = $request->input('firm_id') ?: $firm->id;
                $emp->salary = (float) ($request->input('salary') ?? 0);
                $emp->geo_enabled = $request->has('geo_enabled') ? $request->boolean('geo_enabled') : true;
                $emp->policy_id = $request->input('policy_id') ?: Policy::first()?->id;
                $emp->shift_id = $request->input('shift_id') ?: Shift::first()?->id;
                $emp->source = 'Web';
                $emp->geo_status = 'Inside fence';
            }

            $emp->name = $request->name;
            $emp->phone = $resolvedPhone;
            if (!filled($emp->emp_code) && $request->filled('emp_code')) {
                $emp->emp_code = strtoupper(trim($request->emp_code));
            }
            if ($request->exists('designation')) {
                $emp->designation = trim((string) $request->input('designation')) ?: ($emp->designation ?: 'Staff');
            }
            if ($request->exists('department')) {
                $emp->department = trim((string) $request->input('department')) ?: ($emp->department ?: 'General');
            }
            if ($request->exists('location')) {
                $emp->location = trim((string) $request->input('location')) ?: ($request->input('city') ?: 'Ahmedabad');
            }
            if ($request->exists('firm_id') && $request->input('firm_id')) {
                $emp->firm_id = $request->input('firm_id');
            }
            if ($request->exists('salary')) {
                $emp->salary = $request->input('salary') === null || $request->input('salary') === '' ? 0.0 : (float) $request->input('salary');
            }
            if ($request->exists('joining_date')) {
                $emp->joining_date = $request->input('joining_date') ?: null;
            }
            if ($request->exists('manager')) {
                $emp->manager = $request->input('manager') ?: null;
            }
            if ($request->has('geo_enabled')) {
                $emp->geo_enabled = $request->boolean('geo_enabled');
            }
            if ($request->exists('policy_id')) {
                $emp->policy_id = $request->input('policy_id') ?: null;
            }
            if ($request->exists('shift_id')) {
                $emp->shift_id = $request->input('shift_id') ?: null;
            }
            $emp->fill($this->extractExtendedEmployeeFields($request));
            $emp->save();

            if ($request->filled('zkt_device_employee_id')) {
                $zktDeviceCode = strtoupper(trim((string) ($request->input('zkt_device_code') ?: 'ZKT-MAIN')));
                $rawZktId = trim((string) $request->input('zkt_device_employee_id'));
                $zktDeviceEmpId = ltrim($rawZktId, '0') ?: $rawZktId;
                if ($zktDeviceEmpId !== '') {
                    EmployeeDeviceMapping::updateOrCreate(
                        [
                            'employee_id' => $emp->id,
                            'device_code' => $zktDeviceCode,
                        ],
                        [
                            'device_name' => 'Main Biometric',
                            'device_employee_id' => $zktDeviceEmpId,
                            'source_type' => 'ZKT Excel',
                            'is_active' => true,
                            'created_by' => $authUser->id,
                            'updated_by' => $authUser->id,
                        ]
                    );
                }
            }

            $this->auditService->log(
                'User Updated',
                'User Management',
                "Administrator {$authUser->name} updated account details for {$user->name}.",
                $authUser,
                null,
                ['user_id' => $user->id, 'role' => $user->role],
                $request->ip()
            );

            $fresh = $user->fresh(['employee.firm', 'employee.shift', 'employee.policy', 'employee.salaryStructure', 'employee.deviceMappings']);

            return response()->json([
                'success' => true,
                'status' => 'success',
                'message' => "User {$user->name} updated successfully.",
                'user' => $fresh,
                'data' => $fresh,
            ]);
        });
    }

    /**
     * Change role of a user.
     */
    public function changeRole(Request $request, int $id): JsonResponse
    {
        $authUser = $request->user();
        if ($err = $this->authorizeHrAccess($authUser)) {
            return $err;
        }

        $request->validate([
            'role' => ['required', Rule::in(['super_admin', 'admin', 'hr', 'employee', 'staff'])],
        ]);

        $user = User::findOrFail($id);

        if ($err = $this->guardHrTargetPrivilege($authUser, $user, $request->role)) {
            return $err;
        }

        if ($authUser->id === $user->id) {
            return response()->json([
                'status' => 'error',
                'message' => 'You cannot modify your own role.',
            ], 422);
        }

        $oldRole = $user->role;
        $user->role = $request->role;
        $user->save();

        $this->auditService->log(
            'Role Changed',
            'User Management',
            "Administrator {$authUser->name} changed role of {$user->name} from '{$oldRole}' to '{$user->role}'.",
            $authUser,
            null,
            ['user_id' => $user->id, 'old_role' => $oldRole, 'new_role' => $user->role],
            $request->ip()
        );

        return response()->json([
            'status' => 'success',
            'message' => "Role for {$user->name} changed to '{$user->role}'.",
            'data' => ['id' => $user->id, 'role' => $user->role],
        ]);
    }

    /**
     * Admin password reset for a user.
     */
    public function resetPassword(Request $request, int $id): JsonResponse
    {
        $authUser = $request->user();
        if ($err = $this->authorizeHrAccess($authUser)) {
            return $err;
        }

        $request->validate([
            'password' => 'required|string|min:8',
        ]);

        $user = User::findOrFail($id);

        if ($err = $this->guardHrTargetPrivilege($authUser, $user)) {
            return $err;
        }

        $user->password = Hash::make($request->password);
        $user->save();

        $this->auditService->log(
            'Password Reset by Admin',
            'User Management',
            "Administrator {$authUser->name} reset the password for {$user->name}.",
            $authUser,
            null,
            ['user_id' => $user->id],
            $request->ip()
        );

        return response()->json([
            'success' => true,
            'status' => 'success',
            'message' => "Password for {$user->name} has been reset successfully.",
        ]);
    }

    /**
     * Get lookup metadata for onboarding (firms, shifts, policies, next code).
     */
    public function metadata(Request $request): JsonResponse
    {
        $authUser = $request->user();
        if ($err = $this->authorizeHrAccess($authUser)) {
            return $err;
        }

        // Ensure default firms, shifts, and policies exist on fresh/unseeded databases
        if (Firm::count() === 0) {
            Firm::firstOrCreate(['name' => 'Aazovo Trade Innovation'], ['code' => 'ATI', 'location' => 'Ahmedabad']);
            Firm::firstOrCreate(['name' => 'OM Communication'], ['code' => 'OMC', 'location' => 'Ahmedabad']);
        }

        if (Shift::count() === 0) {
            Shift::firstOrCreate(['code' => 'shift-gen'], ['name' => 'General shift', 'start_time' => '10:00', 'end_time' => '19:30']);
        }

        if (Policy::count() === 0) {
            $defaultShift = Shift::first();
            Policy::firstOrCreate(['code' => 'pol-office'], [
                'name' => 'Office policy',
                'shift_id' => $defaultShift?->id,
                'late_grace' => 15,
                'early_grace' => 0,
                'half_day_hours' => 4,
                'full_day_hours' => 8,
                'ot_grace' => 30,
                'min_ot_mins' => 0,
            ]);
        }

        $firms = Firm::all();
        $shifts = Shift::all();
        $policies = Policy::all();

        // Calculate next recommended employee code
        $lastEmp = Employee::orderBy('id', 'desc')->first();
        $nextCode = 'EMP-101';
        if ($lastEmp && preg_match('/EMP-(\d+)/', $lastEmp->emp_code, $matches)) {
            $nextNum = ((int) $matches[1]) + 1;
            $nextCode = 'EMP-' . $nextNum;
        }

        return response()->json([
            'success' => true,
            'status' => 'success',
            'firms' => $firms,
            'shifts' => $shifts,
            'policies' => $policies,
            'suggested_emp_code' => $nextCode,
            'next_emp_code' => $nextCode,
            'aazovo_api_configured' => !empty(config('services.aazovo_portal.token')),
            'aazovo_api_base_url' => config('services.aazovo_portal.base_url'),
        ]);
    }

    /**
     * Fetch users from external Aazovo Portal API (read-only GET) and import into HRMS.
     */
    public function importFromAazovoApi(Request $request, AazovoApiUserImportService $importer): JsonResponse
    {
        $authUser = $request->user();
        if (!$authUser || !$authUser->isAdmin()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Importing users from external Aazovo Portal requires Administrator privileges.',
            ], 403);
        }

        $validated = $request->validate([
            'mode' => 'nullable|in:endpoint,legacy_scan',
            'endpoint_url' => 'nullable|url|max:1000',
            'roles_url' => 'nullable|url|max:1000',
            'base_url' => 'nullable|url|max:1000',
            'token' => 'nullable|string',
            'start_id' => 'nullable|integer|min:1|max:2000',
            'end_id' => 'nullable|integer|min:1|max:2000',
            'include_inactive' => 'nullable|boolean',
            'map_directors_as_admin' => 'nullable|boolean',
            'firm_id' => 'nullable|integer|exists:firms,id',
            'default_password' => 'nullable|string|min:8|max:100',
            'default_salary' => 'nullable|numeric|min:0',
        ]);

        try {
            $summary = $importer->importFromApi($validated);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        } catch (\RuntimeException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 502);
        }

        $this->auditService->log(
            'Aazovo API Users Imported',
            'User Management',
            "Administrator {$authUser->name} imported {$summary['total_fetched']} record(s) from Aazovo API ({$summary['created']} created, {$summary['updated']} updated, {$summary['skipped']} skipped).",
            $authUser,
            null,
            [
                'total_fetched' => $summary['total_fetched'],
                'created' => $summary['created'],
                'updated' => $summary['updated'],
                'skipped' => $summary['skipped'],
                'errors_count' => count($summary['errors']),
            ],
            $request->ip()
        );

        return response()->json([
            'success' => true,
            'status' => 'success',
            'message' => "Imported {$summary['total_fetched']} user(s) from Aazovo API ({$summary['created']} created, {$summary['updated']} updated).",
            'summary' => $summary,
        ]);
    }

    private function extendedOnboardingRules(): array
    {
        return [
            'external_source' => 'nullable|string|max:40',
            'external_id' => 'nullable|integer|min:1',
            'external_role_id' => 'nullable|integer|min:1',
            'external_role_name' => 'nullable|string|max:120',
            'external_status' => 'nullable|string|max:40',
            'job_status' => 'nullable|string|max:60',
            'employee_type' => 'nullable|string|max:60',
            'experience' => 'nullable|string|max:100',
            'mobile_number_code' => 'nullable|string|max:15',
            'mobile_number' => 'nullable|string|max:30',
            'avatar' => 'nullable|string|max:500',
            'profile_color' => 'nullable|string|max:30',
            'date_of_birth' => 'nullable|date',
            'age' => 'nullable|integer|min:14|max:120',
            'gender' => 'nullable|string|max:30',
            'marital_status' => 'nullable|string|max:30',
            'blood_group' => 'nullable|string|max:15',
            'nationality' => 'nullable|string|max:80',
            'emergency_contact_code' => 'nullable|string|max:15',
            'emergency_contact' => 'nullable|string|max:30',
            'company_numbers' => 'nullable|array',
            'permanent_address' => 'nullable|string|max:2000',
            'local_address' => 'nullable|string|max:2000',
            'country' => 'nullable|string|max:80',
            'state' => 'nullable|string|max:80',
            'city' => 'nullable|string|max:80',
            'reporting_hr_id' => 'nullable|integer|min:1',
            'reporting_head_ids' => 'nullable|array',
            'zone_ids' => 'nullable|array',
            'is_zone_head' => 'nullable|boolean',
            'onboarding_checklist' => 'nullable|array',
            'exit_clearance' => 'nullable|array',
            'bank_details' => 'nullable|array',
            'assigned_assets' => 'nullable|array',
            'user_documents' => 'nullable|array',
            'external_metadata' => 'nullable|array',
        ];
    }

    private function extractExtendedEmployeeFields(Request $request): array
    {
        $fields = [
            'external_source',
            'external_id',
            'external_role_id',
            'external_role_name',
            'external_status',
            'job_status',
            'employee_type',
            'experience',
            'mobile_number_code',
            'mobile_number',
            'avatar',
            'profile_color',
            'date_of_birth',
            'age',
            'gender',
            'marital_status',
            'blood_group',
            'nationality',
            'emergency_contact_code',
            'emergency_contact',
            'company_numbers',
            'permanent_address',
            'local_address',
            'country',
            'state',
            'city',
            'reporting_hr_id',
            'reporting_head_ids',
            'zone_ids',
            'is_zone_head',
            'onboarding_checklist',
            'exit_clearance',
            'bank_details',
            'assigned_assets',
            'user_documents',
            'external_metadata',
        ];

        $out = [];
        foreach ($fields as $f) {
            if ($request->exists($f)) {
                $out[$f] = $f === 'is_zone_head' ? $request->boolean($f) : $request->input($f);
            }
        }
        return $out;
    }

    private function resolveCombinedPhone(Request $request): ?string
    {
        $explicit = trim((string) ($request->input('phone') ?? ''));
        if ($explicit !== '') {
            return $explicit;
        }
        $num = trim((string) ($request->input('mobile_number') ?? ''));
        if ($num === '') {
            return null;
        }
        $code = trim((string) ($request->input('mobile_number_code') ?? ''));
        return $code !== '' ? "{$code} {$num}" : $num;
    }
}
