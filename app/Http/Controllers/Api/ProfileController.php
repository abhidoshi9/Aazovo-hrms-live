<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Firm;
use App\Models\Policy;
use App\Models\Shift;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class ProfileController extends Controller
{
    protected AuditService $auditService;

    public function __construct(AuditService $auditService)
    {
        $this->auditService = $auditService;
    }

    /**
     * Get the authenticated user's full profile, linked employee record, and local lookup metadata.
     */
    public function getProfile(Request $request): JsonResponse
    {
        $user = $request->user()->load(['employee.firm', 'employee.policy', 'employee.shift', 'employee.salaryStructure']);
        $userData = $this->formatUserProfile($user);

        return response()->json([
            'success' => true,
            'status' => 'success',
            'user' => $userData,
            'data' => $userData,
            'metadata' => [
                'firms' => Firm::all(),
                'shifts' => Shift::all(),
                'policies' => Policy::all(),
            ],
        ]);
    }

    /**
     * Update personal, employment, onboarding, and record details in the local database.
     */
    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user()->load('employee');
        $empId = $user->employee?->id;

        $request->validate([
            'name' => 'required|string|max:255',
            'email' => "required|email|max:255|unique:users,email,{$user->id}",
            'phone' => 'nullable|string|max:30',
            'emp_code' => ['nullable', 'string', 'max:50', Rule::unique('employees', 'emp_code')->ignore($empId)],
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
        ]);

        $existingEmp = $user->employee;
        if ($existingEmp && filled($existingEmp->emp_code) && $request->filled('emp_code')) {
            $incomingCode = strtoupper(trim((string) $request->input('emp_code')));
            $lockedCode = strtoupper(trim((string) $existingEmp->emp_code));
            if ($incomingCode !== $lockedCode) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Employee ID is locked and cannot be edited.',
                    'errors' => [
                        'emp_code' => ['Employee ID cannot be edited once assigned.'],
                    ],
                ], 422);
            }
        }

        $oldName = $user->name;

        $user = DB::transaction(function () use ($request, $user) {
            $resolvedPhone = $this->resolveCombinedPhone($request);

            $user->name = $request->name;
            $user->email = $request->email;
            $user->phone = $resolvedPhone;
            if ($request->exists('avatar')) {
                $user->avatar = $request->input('avatar');
            }
            $user->save();

            $extendedFields = [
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

            $hasEmployeeInputs = $user->employee !== null || collect(array_merge([
                'emp_code', 'designation', 'department', 'location', 'firm_id',
                'salary', 'joining_date', 'manager', 'geo_enabled', 'policy_id', 'shift_id',
            ], $extendedFields))->contains(fn ($key) => $request->exists($key));

            if ($hasEmployeeInputs) {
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

                foreach ($extendedFields as $field) {
                    if ($request->exists($field)) {
                        $emp->{$field} = $field === 'is_zone_head'
                            ? $request->boolean($field)
                            : $request->input($field);
                    }
                }

                $emp->save();
            }

            return $user->fresh(['employee.firm', 'employee.policy', 'employee.shift', 'employee.salaryStructure']);
        });

        $this->auditService->log(
            'Profile Updated',
            'Account',
            "User {$user->name} updated their profile details.",
            $user,
            null,
            ['old_name' => $oldName, 'new_name' => $user->name, 'email' => $user->email],
            $request->ip()
        );

        $payload = $this->formatUserProfile($user);

        return response()->json([
            'success' => true,
            'status' => 'success',
            'message' => 'Profile information updated successfully.',
            'user' => $payload,
            'data' => $payload,
        ]);
    }

    private function resolveCombinedPhone(Request $request): ?string
    {
        $explicit = trim((string) ($request->input('phone') ?? ''));
        $num = trim((string) ($request->input('mobile_number') ?? ''));
        $code = trim((string) ($request->input('mobile_number_code') ?? ''));

        if ($request->exists('mobile_number') && $num !== '') {
            return $code !== '' ? "{$code} {$num}" : $num;
        }
        if ($explicit !== '') {
            return $explicit;
        }
        return $num !== '' ? ($code !== '' ? "{$code} {$num}" : $num) : null;
    }

    private function formatUserProfile(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'avatar' => $user->avatar_url,
            'avatar_url' => $user->avatar_url,
            'role' => $user->role,
            'is_active' => (bool) $user->is_active,
            'last_login_at' => $user->last_login_at ? $user->last_login_at->format('Y-m-d H:i:s') : null,
            'created_at' => $user->created_at ? $user->created_at->format('Y-m-d H:i:s') : null,
            'preferences' => $user->preferences ?: [
                'theme' => 'light',
                'email_notifications' => true,
                'in_app_notifications' => true,
            ],
            'employee' => $user->employee,
        ];
    }

    /**
     * Upload and update user profile picture.
     */
    public function uploadAvatar(Request $request): JsonResponse
    {
        $request->validate([
            'avatar' => 'required|image|mimes:jpeg,png,jpg,webp|max:2048', // 2MB max
        ]);

        $user = $request->user();

        // Delete old avatar file if stored locally
        if ($user->avatar && Storage::disk('public')->exists($user->avatar)) {
            Storage::disk('public')->delete($user->avatar);
        }

        $file = $request->file('avatar');
        $fileName = 'avatar_' . $user->id . '_' . time() . '.' . $file->getClientOriginalExtension();
        $path = $file->storeAs('avatars', $fileName, 'public');

        $user->avatar = $path;
        $user->save();

        if ($user->employee) {
            $user->employee->avatar = $path;
            $user->employee->save();
        }

        $this->auditService->log(
            'Avatar Changed',
            'Account',
            "User {$user->name} uploaded a new profile picture.",
            $user,
            null,
            ['path' => $path],
            $request->ip()
        );

        return response()->json([
            'success' => true,
            'status' => 'success',
            'message' => 'Profile picture updated successfully.',
            'avatar_url' => $user->avatar_url,
            'user' => $user,
        ]);
    }

    /**
     * Remove the user's profile picture.
     */
    public function removeAvatar(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->avatar && Storage::disk('public')->exists($user->avatar)) {
            Storage::disk('public')->delete($user->avatar);
        }

        $user->avatar = null;
        $user->save();

        if ($user->employee) {
            $user->employee->avatar = null;
            $user->employee->save();
        }

        $this->auditService->log(
            'Avatar Removed',
            'Account',
            "User {$user->name} removed their profile picture.",
            $user,
            null,
            null,
            $request->ip()
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Profile picture removed successfully.',
            'avatar_url' => null,
        ]);
    }

    /**
     * Update user password securely.
     */
    public function updatePassword(Request $request): JsonResponse
    {
        $request->validate([
            'current_password' => 'required|string',
            'new_password' => 'required|string|min:8|different:current_password|confirmed',
        ], [
            'new_password.different' => 'The new password must be different from your current password.',
            'new_password.confirmed' => 'The new password confirmation does not match.',
            'new_password.min' => 'The new password must be at least 8 characters.',
        ]);

        $user = $request->user();

        if (!Hash::check($request->current_password, $user->password)) {
            return response()->json([
                'status' => 'error',
                'message' => 'The current password entered is incorrect.',
                'errors' => ['current_password' => ['The current password entered is incorrect.']],
            ], 422);
        }

        $user->password = Hash::make($request->new_password);
        $user->save();

        $this->auditService->log(
            'Password Changed',
            'Security',
            "User {$user->name} changed their account password.",
            $user,
            null,
            null,
            $request->ip()
        );

        return response()->json([
            'success' => true,
            'status' => 'success',
            'message' => 'Password updated successfully.',
        ]);
    }

    /**
     * Update basic user account preferences.
     */
    public function updatePreferences(Request $request): JsonResponse
    {
        $request->validate([
            'theme' => 'nullable|string|in:light,dark,system',
            'email_notifications' => 'nullable|boolean',
            'in_app_notifications' => 'nullable|boolean',
        ]);

        $user = $request->user();
        $currentPrefs = $user->preferences ?: [
            'theme' => 'light',
            'email_notifications' => true,
            'in_app_notifications' => true,
        ];

        $updatedPrefs = array_merge($currentPrefs, $request->only([
            'theme',
            'email_notifications',
            'in_app_notifications',
        ]));

        $user->preferences = $updatedPrefs;
        $user->save();

        return response()->json([
            'success' => true,
            'status' => 'success',
            'message' => 'Account preferences saved successfully.',
            'preferences' => $updatedPrefs,
        ]);
    }
}
