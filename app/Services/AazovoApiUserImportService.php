<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\Firm;
use App\Models\Policy;
use App\Models\Shift;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Client\Pool;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class AazovoApiUserImportService
{
    /**
     * Fetch users and roles from the external Aazovo portal using strictly read-only GET requests
     * and upsert them idempotently into HRMS users + employees tables.
     */
    public function importFromApi(array $options = []): array
    {
        @set_time_limit(180);

        if (!Schema::hasColumn('employees', 'external_source')) {
            throw new \RuntimeException("Database migration required: please run 'php artisan migrate --force' on the server so the new employee onboarding columns exist.");
        }

        $endpointUrl = trim((string) ($options['endpoint_url'] ?? ''));
        $rolesUrl = trim((string) ($options['roles_url'] ?? ''));
        $rawBaseUrl = trim((string) ($options['base_url'] ?? config('services.aazovo_portal.base_url', 'https://api.aazovo.com')));
        $mode = trim((string) ($options['mode'] ?? ''));

        $targetPath = trim((string) parse_url($endpointUrl !== '' ? $endpointUrl : $rawBaseUrl, PHP_URL_PATH), '/');
        if ($mode === '') {
            if ($endpointUrl !== '' || ($targetPath !== '' && !isset($options['start_id']) && !isset($options['end_id']))) {
                $mode = 'endpoint';
                if ($endpointUrl === '') {
                    $endpointUrl = $rawBaseUrl;
                }
            } else {
                $mode = 'legacy_scan';
            }
        } elseif ($mode === 'legacy_scan' && $targetPath !== '') {
            // Never append /api/roles or /api/employee/{id} onto a URL that already points to an endpoint path (e.g. /api/current-employee)
            $mode = 'endpoint';
            if ($endpointUrl === '') {
                $endpointUrl = $rawBaseUrl;
            }
        }

        $token = trim((string) ($options['token'] ?? ''));
        if ($token === '') {
            $configuredBaseHost = strtolower((string) parse_url((string) config('services.aazovo_portal.base_url', ''), PHP_URL_HOST));
            $targetHost = strtolower((string) parse_url($endpointUrl !== '' ? $endpointUrl : $rawBaseUrl, PHP_URL_HOST));
            if ($mode === 'legacy_scan' || ($configuredBaseHost !== '' && $targetHost === $configuredBaseHost)) {
                $token = trim((string) config('services.aazovo_portal.token', ''));
            }
        }
        $includeInactive = (bool) ($options['include_inactive'] ?? true);
        $mapDirectorsAsAdmin = (bool) ($options['map_directors_as_admin'] ?? false);
        $defaultPassword = (string) ($options['default_password'] ?? config('services.aazovo_portal.default_password') ?: '');
        $defaultSalary = (float) ($options['default_salary'] ?? 0);
        $firmId = $options['firm_id'] ?? null;

        $roleById = [];
        $deptNameById = [];
        $desigNameById = [];
        $rawEmployees = [];

        if ($mode === 'endpoint') {
            $targetUrl = $endpointUrl !== '' ? $endpointUrl : $rawBaseUrl;
            if ($targetUrl === '') {
                throw new \InvalidArgumentException('API Endpoint URL is required.');
            }
            $this->validateExternalUrl($targetUrl);
            if ($rolesUrl !== '') {
                $this->validateExternalUrl($rolesUrl);
                $rolesRes = $this->performGet($rolesUrl, $token);
                if ($rolesRes->status() === 401 || $rolesRes->status() === 403) {
                    throw new \RuntimeException("Roles endpoint rejected credentials ({$rolesRes->status()}).");
                }
                if ($rolesRes->failed()) {
                    throw new \RuntimeException("Roles endpoint failed with HTTP {$rolesRes->status()}.");
                }
                $this->indexRolesMetadata($rolesRes->json() ?? [], $roleById, $deptNameById, $desigNameById);
            }

            $visited = [];
            $nextUrl = $targetUrl;
            $baseHost = strtolower((string) parse_url($targetUrl, PHP_URL_HOST));
            $basePath = '/' . ltrim((string) parse_url($targetUrl, PHP_URL_PATH), '/');
            $pageCount = 0;

            while ($nextUrl !== '' && $pageCount < 100) {
                if (isset($visited[$nextUrl])) {
                    break;
                }
                $visited[$nextUrl] = true;
                $pageCount++;

                $res = $this->performGet($nextUrl, $token);
                if ($res->status() === 401 || $res->status() === 403) {
                    throw new \RuntimeException("API endpoint rejected authentication ({$res->status()}). Please check your Bearer token.");
                }
                if ($res->failed()) {
                    throw new \RuntimeException("API endpoint returned HTTP {$res->status()}.");
                }

                $payload = $res->json();
                if (!is_array($payload)) {
                    throw new \RuntimeException('API endpoint did not return a valid JSON response.');
                }
                $lastPayload = $payload;

                $this->indexRolesMetadata($payload, $roleById, $deptNameById, $desigNameById);
                $batchItems = $this->extractEmployeesFromPayload($payload);
                foreach ($batchItems as $item) {
                    $rawEmployees[] = $item;
                }

                // Follow pagination ONLY if the API explicitly provides a valid next_page_url within current_page < last_page
                $currentPage = data_get($payload, 'current_page')
                    ?? data_get($payload, 'meta.current_page')
                    ?? data_get($payload, 'data.current_page');
                $lastPage = data_get($payload, 'last_page')
                    ?? data_get($payload, 'meta.last_page')
                    ?? data_get($payload, 'data.last_page');

                if (is_numeric($currentPage) && is_numeric($lastPage) && (int) $currentPage >= (int) $lastPage) {
                    break;
                }

                $candidateNext = data_get($payload, 'next_page_url')
                    ?? data_get($payload, 'links.next')
                    ?? data_get($payload, 'meta.next_page_url')
                    ?? data_get($payload, 'data.next_page_url');

                if (!is_string($candidateNext) || trim($candidateNext) === '' || empty($batchItems)) {
                    break;
                }

                $candidateNext = trim($candidateNext);
                $this->validateExternalUrl($candidateNext);
                $nextHost = strtolower((string) parse_url($candidateNext, PHP_URL_HOST));
                $nextPath = '/' . ltrim((string) parse_url($candidateNext, PHP_URL_PATH), '/');

                // Never step outside the same host & endpoint path
                if ($nextHost !== $baseHost || !str_starts_with($nextPath, $basePath)) {
                    break;
                }

                $nextUrl = $candidateNext;
            }
        } else {
            if ($token === '') {
                throw new \InvalidArgumentException('API Bearer token is required for legacy ID range scanning.');
            }
            $baseUrl = rtrim($rawBaseUrl, '/');
            $this->validateExternalUrl($baseUrl);

            $startId = max(1, (int) ($options['start_id'] ?? config('services.aazovo_portal.scan_start_id', 1)));
            $endId = max($startId, (int) ($options['end_id'] ?? config('services.aazovo_portal.scan_end_id', 150)));

            // 1. Read-only GET /api/roles
            $rolesRes = $this->performGet("{$baseUrl}/api/roles", $token);

            if ($rolesRes->status() === 401) {
                throw new \RuntimeException('Aazovo Portal API rejected the Bearer token (401 Unauthorized). Please supply a valid, non-expired token.');
            }

            if ($rolesRes->successful()) {
                $this->indexRolesMetadata($rolesRes->json() ?? [], $roleById, $deptNameById, $desigNameById);
            }

            // 2. Read-only GET /api/employee/{id} in fast concurrent chunks
            foreach (array_chunk(range($startId, $endId), 25) as $chunk) {
                $responses = Http::pool(function (Pool $pool) use ($chunk, $baseUrl, $token) {
                    foreach ($chunk as $eid) {
                        $pool->as((string) $eid)
                            ->withToken($token)
                            ->acceptJson()
                            ->connectTimeout(5)
                            ->timeout(8)
                            ->get("{$baseUrl}/api/employee/{$eid}");
                    }
                });

                foreach ($chunk as $eid) {
                    $res = $responses[(string) $eid] ?? null;
                    if (!$res || $res instanceof \Throwable) {
                        continue;
                    }
                    if ($res->status() === 401) {
                        throw new \RuntimeException('Aazovo Portal API token expired or unauthorized during employee fetch (401).');
                    }
                    if ($res->successful()) {
                        $payload = $res->json();
                        if (is_array($payload) && ($payload['status'] ?? false) && is_array($payload['data'] ?? null)) {
                            $rawEmployees[] = $payload['data'];
                        }
                    }
                }
            }
        }

        // Deduplicate fetched entries by external ID / email so paginated responses never double-process
        $deduped = [];
        foreach ($rawEmployees as $row) {
            if (!is_array($row)) {
                continue;
            }
            $k = !empty($row['id']) ? 'id:' . $row['id'] : (!empty($row['email']) ? 'email:' . strtolower(trim((string) $row['email'])) : uniqid('row_', true));
            $deduped[$k] = $row;
        }
        $rawEmployees = array_values($deduped);

        $summary = $this->importPayload($rawEmployees, $roleById, $deptNameById, $desigNameById, [
            'include_inactive' => $includeInactive,
            'map_directors_as_admin' => $mapDirectorsAsAdmin,
            'default_password' => $defaultPassword,
            'default_salary' => $defaultSalary,
            'firm_id' => $firmId,
        ]);

        if (empty($rawEmployees) && isset($lastPayload) && is_array($lastPayload)) {
            $summary['response_keys'] = array_values(array_map('strval', array_keys($lastPayload)));
        }

        return $summary;
    }

    /**
     * Upsert normalized employee records fetched from api.aazovo.com into HRMS.
     */
    public function importPayload(
        array $rawEmployees,
        array $roleById = [],
        array $deptNameById = [],
        array $desigNameById = [],
        array $options = []
    ): array {
        $includeInactive = (bool) ($options['include_inactive'] ?? true);
        $mapDirectorsAsAdmin = (bool) ($options['map_directors_as_admin'] ?? false);
        $defaultPassword = (string) ($options['default_password'] ?? '');
        $defaultSalary = (float) ($options['default_salary'] ?? 0);

        $firm = $options['firm_id']
            ? Firm::find($options['firm_id'])
            : (Firm::first() ?: Firm::firstOrCreate(['name' => 'Aazovo Trade Innovation'], ['code' => 'ATI', 'location' => 'Ahmedabad']));
        $defaultShift = Shift::first();
        $defaultPolicy = Policy::first();

        // Build directory lookups across existing DB records + current fetched batch
        $nameByExternalId = Employee::where('external_source', 'aazovo_api')
            ->whereNotNull('external_id')
            ->pluck('name', 'external_id')
            ->mapWithKeys(fn ($v, $k) => [(int) $k => trim((string) $v)])
            ->all();
        foreach ($rawEmployees as $raw) {
            if (!empty($raw['id']) && !empty($raw['name'])) {
                $nameByExternalId[(int) $raw['id']] = trim((string) $raw['name']);
            }
            $rId = isset($raw['role_id']) ? (int) $raw['role_id'] : null;
            if ($rId && isset($roleById[$rId])) {
                $role = $roleById[$rId];
                if (!empty($raw['department_id']) && !empty($role['department_name']) && empty($deptNameById[(int) $raw['department_id']])) {
                    $deptNameById[(int) $raw['department_id']] = (string) $role['department_name'];
                }
                if (!empty($raw['designation_id']) && !empty($role['designation_name']) && empty($desigNameById[(int) $raw['designation_id']])) {
                    $desigNameById[(int) $raw['designation_id']] = (string) $role['designation_name'];
                }
            }
        }

        // Process active users first so they retain canonical emp_code when inactive duplicates share a code
        usort($rawEmployees, function (array $a, array $b) {
            $aActive = strtolower(trim((string) ($a['status'] ?? ''))) === 'active' ? 0 : 1;
            $bActive = strtolower(trim((string) ($b['status'] ?? ''))) === 'active' ? 0 : 1;
            if ($aActive !== $bActive) {
                return $aActive <=> $bActive;
            }
            return ((int) ($a['id'] ?? 0)) <=> ((int) ($b['id'] ?? 0));
        });

        $created = 0;
        $updated = 0;
        $skipped = 0;
        $matchedEmpCodeCount = 0;
        $missingEmpCodeCount = 0;
        $sampleKeys = [];
        $errors = [];

        foreach ($rawEmployees as $rowIdx => $raw) {
            $extId = isset($raw['id']) && is_numeric($raw['id']) ? (int) $raw['id'] : null;
            $email = strtolower(trim((string) ($raw['email'] ?? $raw['official_email'] ?? $raw['personal_email'] ?? '')));
            $name = trim((string) ($raw['name'] ?? $raw['full_name'] ?? trim(($raw['first_name'] ?? '') . ' ' . ($raw['last_name'] ?? ''))));
            if (array_key_exists('is_active', $raw) && is_bool($raw['is_active'])) {
                $isActive = $raw['is_active'];
                $rawStatus = $isActive ? 'active' : 'inactive';
            } else {
                $rawStatus = trim((string) ($raw['status'] ?? ''));
                if ($rawStatus === '') {
                    $rawStatus = 'active';
                }
                $isActive = in_array(strtolower($rawStatus), ['active', '1', 'true', 'enabled'], true);
            }

            if (!$includeInactive && !$isActive) {
                $skipped++;
                continue;
            }

            if ($email === '' || $name === '') {
                $skipped++;
                $errors[] = "Skipped external ID {$extId}: missing name or email.";
                continue;
            }

            try {
                $extractedCode = $this->extractCandidateEmpCode($raw);
                if ($extractedCode !== '') {
                    $matchedEmpCodeCount++;
                } else {
                    $missingEmpCodeCount++;
                    if (empty($sampleKeys)) {
                        $sampleKeys = array_values(array_map('strval', array_keys($raw)));
                    }
                }

                $wasCreated = DB::transaction(function () use (
                    $raw,
                    $extId,
                    $email,
                    $name,
                    $rawStatus,
                    $isActive,
                    $roleById,
                    $deptNameById,
                    $desigNameById,
                    $nameByExternalId,
                    $mapDirectorsAsAdmin,
                    $defaultPassword,
                    $defaultSalary,
                    $firm,
                    $defaultShift,
                    $defaultPolicy,
                    $extractedCode
                ) {
                    $existingEmp = $extId
                        ? Employee::where('external_source', 'aazovo_api')->where('external_id', $extId)->first()
                        : null;
                    $existingUser = $existingEmp?->user ?: User::whereRaw('LOWER(email) = ?', [$email])->first();
                    if (!$existingEmp && $existingUser?->employee) {
                        $existingEmp = $existingUser->employee;
                    }

                    $roleId = isset($raw['role_id']) && $raw['role_id'] !== null ? (int) $raw['role_id'] : (isset($raw['role']['id']) ? (int) $raw['role']['id'] : null);
                    $roleMeta = $roleId ? ($roleById[$roleId] ?? null) : null;
                    $extRoleName = $roleMeta['name']
                        ?? (is_string($raw['role_name'] ?? null) ? $raw['role_name'] : null)
                        ?? (is_string($raw['role']['name'] ?? null) ? $raw['role']['name'] : null)
                        ?? (is_string($raw['role'] ?? null) ? $raw['role'] : null);

                    $deptId = isset($raw['department_id']) ? (int) $raw['department_id'] : (isset($raw['department']['id']) ? (int) $raw['department']['id'] : 0);
                    $desigId = isset($raw['designation_id']) ? (int) $raw['designation_id'] : (isset($raw['designation']['id']) ? (int) $raw['designation']['id'] : 0);
                    $inlineDeptName = $this->nameOrScalar($raw['department_name'] ?? null)
                        ?? $this->nameOrScalar($raw['department'] ?? null);
                    $inlineDesigName = $this->nameOrScalar($raw['designation_name'] ?? null)
                        ?? $this->nameOrScalar($raw['designation'] ?? null);

                    $department = $inlineDeptName
                        ?? $roleMeta['department_name']
                        ?? ($deptId > 0 ? ($deptNameById[$deptId] ?? "Department #{$deptId}") : ($existingEmp?->department ?: 'General'));
                    $designation = $inlineDesigName
                        ?? $roleMeta['designation_name']
                        ?? ($desigId > 0 ? ($desigNameById[$desigId] ?? "Designation #{$desigId}") : ($existingEmp?->designation ?: 'Staff'));

                    $hrmsRole = $this->resolveHrmsRole($existingUser, $roleId, $extRoleName, $email, $mapDirectorsAsAdmin, $department, $designation);
                    if ($designation === 'Staff' && in_array($hrmsRole, ['super_admin', 'admin'], true) && !$inlineDesigName && !($roleMeta['designation_name'] ?? null)) {
                        $designation = 'Administrator';
                    }
                    $phoneNumberInput = $raw['mobile_number'] ?? $raw['mobile'] ?? $raw['phone'] ?? null;
                    $phoneFormatted = $this->formatPhone($raw['mobile_number_code'] ?? null, $phoneNumberInput);
                    $avatarPath = $raw['profile_pic_path'] ?? $raw['avatar_url'] ?? $raw['avatar'] ?? null;

                    $isNewUser = !$existingUser;
                    if ($isNewUser) {
                        $passwordToSet = $defaultPassword !== '' ? $defaultPassword : Str::random(20);
                        $user = User::create([
                            'name' => $name,
                            'email' => $email,
                            'phone' => $phoneFormatted,
                            'avatar' => $avatarPath,
                            'password' => Hash::make($passwordToSet),
                            'role' => $hrmsRole,
                            'is_active' => $isActive,
                            'preferences' => [
                                'theme' => 'light',
                                'email_notifications' => true,
                                'in_app_notifications' => true,
                            ],
                        ]);
                    } else {
                        $user = $existingUser;
                        $user->fill([
                            'name' => $name,
                            'email' => $email,
                            'phone' => $phoneFormatted ?: $user->phone,
                            'avatar' => $avatarPath ?? $user->avatar,
                            'role' => $hrmsRole,
                            'is_active' => $isActive,
                        ]);
                        $user->save();
                    }

                    $candidateCode = $extractedCode;
                    if ($candidateCode === '' && $existingEmp?->emp_code) {
                        $candidateCode = $existingEmp->emp_code;
                    }
                    $empCode = $this->resolveUniqueEmpCode(
                        $candidateCode,
                        $extId,
                        $existingEmp?->id
                    );

                    $reportingHeadIds = $this->decodeIntArray($raw['reporting_head_id'] ?? null);
                    $managerNames = array_values(array_filter(array_map(
                        fn ($rid) => $nameByExternalId[(int) $rid] ?? null,
                        $reportingHeadIds
                    )));
                    $managerStr = !empty($managerNames) ? implode(', ', $managerNames) : ($existingEmp?->manager ?: 'Management');

                    $city = $this->nameOrScalar($raw['city'] ?? null);
                    $state = $this->nameOrScalar($raw['state'] ?? null);
                    $country = $this->nameOrScalar($raw['country'] ?? null);
                    $location = $city ?: ($state ?: ($existingEmp?->location ?: 'Ahmedabad'));

                    $itemFirmName = $this->nameOrScalar($raw['firm'] ?? null);
                    $resolvedFirmId = $existingEmp?->firm_id ?: $firm?->id;
                    if ($itemFirmName !== null) {
                        $itemFirm = Firm::firstOrCreate(
                            ['name' => $itemFirmName],
                            ['code' => strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $itemFirmName), 0, 4)) ?: 'FIRM', 'location' => $location]
                        );
                        $resolvedFirmId = $itemFirm->id;
                    }

                    $rawBankDetails = $raw['user_banks'] ?? $raw['bank_details'] ?? null;

                    $empAttributes = [
                        'emp_code' => $empCode,
                        'external_source' => 'aazovo_api',
                        'external_id' => $extId,
                        'external_role_id' => $roleId,
                        'external_role_name' => $extRoleName,
                        'external_status' => $rawStatus,
                        'user_id' => $user->id,
                        'name' => $name,
                        'phone' => $phoneFormatted,
                        'mobile_number_code' => $this->scalarOrNull($raw['mobile_number_code'] ?? null),
                        'mobile_number' => $this->scalarOrNull($phoneNumberInput),
                        'avatar' => $avatarPath ?? $existingEmp?->avatar,
                        'profile_color' => $this->scalarOrNull($raw['color'] ?? null),
                        'designation' => $designation,
                        'department' => $department,
                        'job_status' => $this->scalarOrNull($raw['job_status'] ?? null),
                        'employee_type' => $this->scalarOrNull($raw['employee_type'] ?? $raw['emp_type'] ?? null),
                        'experience' => $this->scalarOrNull($raw['experience'] ?? null),
                        'location' => $location,
                        'permanent_address' => $this->scalarOrNull($raw['permanent_address'] ?? null),
                        'local_address' => $this->scalarOrNull($raw['local_address'] ?? null),
                        'country' => $country,
                        'state' => $state,
                        'city' => $city,
                        'firm_id' => $resolvedFirmId,
                        'salary' => $existingEmp ? $existingEmp->salary : $defaultSalary,
                        'joining_date' => $this->parseDate($raw['date_of_joining'] ?? $raw['doj'] ?? null) ?: $existingEmp?->joining_date,
                        'date_of_birth' => $this->parseDate($raw['date_of_birth'] ?? null),
                        'age' => isset($raw['age']) && is_numeric($raw['age']) ? (int) $raw['age'] : null,
                        'gender' => $this->scalarOrNull($raw['gender'] ?? null),
                        'marital_status' => $this->scalarOrNull($raw['marital_status'] ?? null),
                        'blood_group' => $this->scalarOrNull($raw['blood_group'] ?? null),
                        'nationality' => isset($raw['nationality_id']) && $raw['nationality_id'] !== null ? (string) $raw['nationality_id'] : null,
                        'emergency_contact_code' => $this->scalarOrNull($raw['emergency_contact_code'] ?? null),
                        'emergency_contact' => $this->scalarOrNull($raw['emergency_contact'] ?? null),
                        'company_numbers' => is_array($raw['company_number'] ?? null) ? $raw['company_number'] : [],
                        'manager' => $managerStr,
                        'reporting_hr_id' => isset($raw['reporting_hr_id']) && is_numeric($raw['reporting_hr_id']) ? (int) $raw['reporting_hr_id'] : null,
                        'reporting_head_ids' => $reportingHeadIds,
                        'zone_ids' => $this->decodeIntArray($raw['zone_id'] ?? null),
                        'is_zone_head' => (bool) ($raw['is_zone_head'] ?? false),
                        'policy_id' => $existingEmp?->policy_id ?: $defaultPolicy?->id,
                        'shift_id' => $existingEmp?->shift_id ?: $defaultShift?->id,
                        'geo_enabled' => $existingEmp ? (bool) $existingEmp->geo_enabled : true,
                        'source' => $existingEmp?->source ?: 'Aazovo API',
                        'geo_status' => $existingEmp?->geo_status ?: 'Inside fence',
                        'onboarding_checklist' => [
                            'policy_training' => (bool) ($raw['policy_training'] ?? false),
                            'kra_kpi_explain' => (bool) ($raw['kra_kpi_explain'] ?? false),
                            'system_access' => (bool) ($raw['system_access'] ?? false),
                            'hr_training_completed' => (bool) ($raw['hr_training_completed'] ?? false),
                            'hr_training_completed_remarks' => $this->scalarOrNull($raw['hr_training_completed_remarks'] ?? null),
                            'training_date_of_completion' => $this->parseDate($raw['training_date_of_completion'] ?? null),
                            'training_remark' => $this->scalarOrNull($raw['training_remark'] ?? null),
                            'specific_training_date_of_completion' => $this->parseDate($raw['specific_training_date_of_completion'] ?? null),
                            'specific_training_remark' => $this->scalarOrNull($raw['specific_training_remark'] ?? null),
                        ],
                        'exit_clearance' => [
                            'exit_interview_conducted' => (bool) ($raw['exit_interview_conducted'] ?? false),
                            'exit_interview_remark' => $this->scalarOrNull($raw['exit_interview_remark'] ?? null),
                            'resignation_letter_received' => (bool) ($raw['resignation_letter_received'] ?? false),
                            'resignation_letter_remark' => $this->scalarOrNull($raw['resignation_letter_remark'] ?? null),
                            'company_assets_returned' => (string) ($raw['company_assets_returned'] ?? '0'),
                            'assets_returned_remarks' => $this->scalarOrNull($raw['assets_returned_remarks'] ?? null),
                            'full_and_final_settlement' => (bool) ($raw['full_and_final_settlement'] ?? false),
                            'fnf_remarks' => $this->scalarOrNull($raw['fnf_remarks'] ?? null),
                            'notice_period_status' => $this->scalarOrNull($raw['notice_period_status'] ?? null),
                            'notice_period_remarks' => $this->scalarOrNull($raw['notice_period_remarks'] ?? null),
                        ],
                        'bank_details' => is_array($rawBankDetails) ? $rawBankDetails : [],
                        'assigned_assets' => is_array($raw['assets'] ?? null) ? $raw['assets'] : [],
                        'user_documents' => is_array($raw['user_documents'] ?? null) ? $raw['user_documents'] : [],
                        'external_metadata' => [
                            'department_id' => $raw['department_id'] ?? ($raw['department']['id'] ?? null),
                            'designation_id' => $raw['designation_id'] ?? ($raw['designation']['id'] ?? null),
                            'country_id' => $raw['country_id'] ?? ($raw['country']['id'] ?? null),
                            'state_id' => $raw['state_id'] ?? ($raw['state']['id'] ?? null),
                            'city_id' => $raw['city_id'] ?? ($raw['city']['id'] ?? null),
                            'nationality_id' => $raw['nationality_id'] ?? null,
                            'category_id' => $raw['category_id'] ?? null,
                            'brand_id' => $raw['brand_id'] ?? null,
                            'product_service_id' => $raw['product_service_id'] ?? null,
                            'product_services' => $raw['product_services'] ?? [],
                        ],
                        'last_synced_at' => Carbon::now(),
                    ];

                    if ($existingEmp) {
                        $existingEmp->update($empAttributes);
                        return false;
                    }

                    Employee::create($empAttributes);
                    return true;
                });

                if ($wasCreated) {
                    $created++;
                } else {
                    $updated++;
                }
            } catch (\Throwable $e) {
                $errors[] = "ID {$extId} ({$email}): " . $e->getMessage();
            }
        }

        return [
            'total_fetched' => count($rawEmployees),
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
            'matched_emp_code_count' => $matchedEmpCodeCount,
            'missing_emp_code_count' => $missingEmpCodeCount,
            'sample_keys' => $sampleKeys,
            'errors' => $errors,
        ];
    }

    private function resolveHrmsRole(?User $existingUser, ?int $roleId, ?string $extRoleName, string $email, bool $mapDirectorsAsAdmin, string $department = '', string $designation = ''): string
    {
        if ($existingUser?->role === 'super_admin') {
            return 'super_admin';
        }
        if ($email === 'admin@aazovo.com' || $roleId === 1 || $extRoleName === 'admin') {
            return $existingUser?->role === 'super_admin' ? 'super_admin' : 'admin';
        }
        if ($extRoleName && str_starts_with(strtolower($extRoleName), 'hr_')) {
            return 'hr';
        }
        $desigLower = strtolower(trim($designation));
        $deptLower = strtolower(trim($department));
        if ($desigLower === 'hr' || str_starts_with($desigLower, 'hr ') || $deptLower === 'hr') {
            return 'hr';
        }
        if ($mapDirectorsAsAdmin && ($roleId === 2 || $extRoleName === 'ho_director' || str_contains(strtoupper($designation), 'DIRECTOR'))) {
            return 'admin';
        }
        if ($existingUser && in_array($existingUser->role, ['admin', 'hr'], true)) {
            return $existingUser->role;
        }
        return 'employee';
    }

    private function extractCandidateEmpCode(array $raw): string
    {
        $candidates = [
            $raw['employee_code'] ?? null,
            $raw['employeeCode'] ?? null,
            $raw['emp_code'] ?? null,
            $raw['empCode'] ?? null,
            $raw['employee_number'] ?? null,
            $raw['employeeNumber'] ?? null,
            $raw['emp_number'] ?? null,
            $raw['empNumber'] ?? null,
            $raw['employee_no'] ?? null,
            $raw['employeeNo'] ?? null,
            $raw['emp_no'] ?? null,
            $raw['empNo'] ?? null,
            $raw['staff_code'] ?? null,
            $raw['staffCode'] ?? null,
            $raw['staff_no'] ?? null,
            $raw['staffNo'] ?? null,
            $raw['user_code'] ?? null,
            $raw['userCode'] ?? null,
            $raw['user_emp_code'] ?? null,
            $raw['userEmpCode'] ?? null,
            $raw['employee_id'] ?? null,
            $raw['employeeId'] ?? null,
            $raw['emp_id'] ?? null,
            $raw['empId'] ?? null,
            $raw['staff_id'] ?? null,
            $raw['staffId'] ?? null,
            $raw['emp_unique_id'] ?? null,
            $raw['employee_unique_id'] ?? null,
            $raw['unique_id'] ?? null,
            $raw['uniqueId'] ?? null,
            $raw['employee_uid'] ?? null,
            $raw['emp_uid'] ?? null,
            $raw['omg_id'] ?? null,
            $raw['omgId'] ?? null,
            $raw['omg_code'] ?? null,
            $raw['omgCode'] ?? null,
            $raw['omg_no'] ?? null,
            $raw['hrms_id'] ?? null,
            $raw['hr_id'] ?? null,
            $raw['hr_code'] ?? null,
            $raw['official_id'] ?? null,
            $raw['official_code'] ?? null,
            $raw['badge_id'] ?? null,
            $raw['badge_no'] ?? null,
            $raw['card_no'] ?? null,
            $raw['member_code'] ?? null,
            $raw['code'] ?? null,
        ];

        $nestedPrefixes = [
            'employee', 'user', 'profile', 'detail', 'details',
            'employee_details', 'employeeDetails', 'employment', 'official', 'office', 'meta',
        ];
        $nestedKeys = [
            'employee_code', 'employeeCode', 'emp_code', 'empCode',
            'employee_number', 'employeeNumber', 'emp_number', 'empNumber',
            'employee_no', 'employeeNo', 'emp_no', 'empNo',
            'staff_code', 'user_code', 'employee_id', 'employeeId',
            'emp_id', 'empId', 'staff_id', 'omg_id', 'omg_code', 'code',
        ];
        foreach ($nestedPrefixes as $prefix) {
            foreach ($nestedKeys as $key) {
                $candidates[] = data_get($raw, "{$prefix}.{$key}");
            }
        }

        foreach ($candidates as $val) {
            if ($val === null || is_bool($val) || is_array($val) || is_object($val)) {
                continue;
            }
            $str = strtoupper(trim((string) $val));
            if ($str !== '') {
                return $str;
            }
        }

        // Accept non-numeric alphanumeric code stored in `id` / `user_id` (e.g. "OMG0071")
        foreach ([$raw['id'] ?? null, $raw['user_id'] ?? null, data_get($raw, 'employee.id'), data_get($raw, 'user.id')] as $idVal) {
            if ($idVal === null || is_bool($idVal) || is_array($idVal) || is_object($idVal)) {
                continue;
            }
            $str = strtoupper(trim((string) $idVal));
            if ($str !== '' && preg_match('/^(?=.*[A-Z])(?=.*\d)[A-Z0-9_-]{3,30}$/', $str)) {
                return $str;
            }
        }

        return $this->scanForEmployeeIdPattern($raw);
    }

    private function scanForEmployeeIdPattern(mixed $value, int $depth = 0): string
    {
        if ($depth > 3 || !is_array($value)) {
            return '';
        }

        $ignoredKeys = [
            'bank_details', 'user_banks', 'assets', 'assigned_assets', 'user_documents',
            'company_number', 'company_numbers', 'email', 'official_email', 'personal_email',
            'name', 'full_name', 'first_name', 'last_name', 'phone', 'mobile_number',
            'avatar', 'profile_pic_path', 'doj', 'date_of_joining', 'date_of_birth',
            'ifsc', 'ifsc_code', 'account_number', 'holder_name', 'password',
            'address', 'permanent_address', 'local_address',
        ];

        foreach ($value as $key => $item) {
            $keyLower = is_string($key) ? strtolower($key) : '';
            if ($keyLower !== '' && in_array($keyLower, $ignoredKeys, true)) {
                continue;
            }
            if (is_array($item)) {
                $nestedMatch = $this->scanForEmployeeIdPattern($item, $depth + 1);
                if ($nestedMatch !== '') {
                    return $nestedMatch;
                }
                continue;
            }
            if ($item === null || is_bool($item) || is_object($item)) {
                continue;
            }
            $str = strtoupper(trim((string) $item));
            if ($str !== '' && preg_match('/^(OMG|EMP)[-_]?\d{2,8}$/', $str)) {
                return $str;
            }
        }

        return '';
    }

    private function resolveUniqueEmpCode(string $candidate, ?int $extId, ?int $ignoreEmpId): string
    {
        $base = $candidate !== '' ? $candidate : ('AZV-' . ($extId ?? Str::upper(Str::random(5))));
        $conflict = Employee::where('emp_code', $base)
            ->when($ignoreEmpId, fn ($q) => $q->where('id', '!=', $ignoreEmpId))
            ->exists();

        if (!$conflict) {
            return $base;
        }

        $disambiguated = $extId ? "{$base}-{$extId}" : ($base . '-' . strtoupper(Str::random(3)));
        if (Employee::where('emp_code', $disambiguated)->when($ignoreEmpId, fn ($q) => $q->where('id', '!=', $ignoreEmpId))->exists()) {
            return $disambiguated . '-' . strtoupper(Str::random(3));
        }

        return $disambiguated;
    }

    private function formatPhone(mixed $code, mixed $number): ?string
    {
        $num = trim((string) ($number ?? ''));
        if ($num === '') {
            return null;
        }
        $c = trim((string) ($code ?? ''));
        return $c !== '' ? "{$c} {$num}" : $num;
    }

    private function parseDate(mixed $value): ?string
    {
        $str = trim((string) ($value ?? ''));
        if ($str === '') {
            return null;
        }
        try {
            return Carbon::parse($str)->setTimezone((string) config('app.timezone', 'Asia/Kolkata'))->format('Y-m-d');
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function decodeIntArray(mixed $value): array
    {
        if (is_array($value)) {
            return array_values(array_filter(array_map('strval', $value)));
        }
        $str = trim((string) ($value ?? ''));
        if ($str === '') {
            return [];
        }
        $decoded = json_decode($str, true);
        if (is_array($decoded)) {
            return array_values(array_filter(array_map('strval', $decoded)));
        }
        return [$str];
    }

    private function nameOrScalar(mixed $value): ?string
    {
        if (is_array($value)) {
            return $this->scalarOrNull($value['name'] ?? $value['title'] ?? $value['label'] ?? null);
        }
        return $this->scalarOrNull($value);
    }

    private function scalarOrNull(mixed $value): ?string
    {
        if ($value === null || is_array($value) || is_object($value)) {
            return null;
        }
        $s = trim((string) $value);
        return $s === '' ? null : $s;
    }

    private function performGet(string $url, string $token = '')
    {
        $client = Http::withHeaders([
            'User-Agent' => 'AazovoHRMS/1.0',
        ])->acceptJson()->connectTimeout(5)->timeout(15);
        if ($token !== '') {
            $client = $client->withToken($token);
        }
        return $client->get($url);
    }

    private function validateExternalUrl(string $url): void
    {
        $parsed = parse_url($url);
        if (!is_array($parsed) || empty($parsed['scheme']) || empty($parsed['host'])) {
            throw new \InvalidArgumentException('Invalid API Endpoint URL.');
        }

        $scheme = strtolower((string) $parsed['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new \InvalidArgumentException('Only http:// and https:// URLs are supported.');
        }

        $host = strtolower((string) $parsed['host']);
        $blockedHosts = ['169.254.169.254', 'metadata.google.internal', 'metadata'];
        if (in_array($host, $blockedHosts, true)) {
            throw new \InvalidArgumentException('Restricted host is not allowed for API import.');
        }

        if (!app()->runningUnitTests()) {
            if (in_array($host, ['localhost', '127.0.0.1', '::1', '0.0.0.0'], true)) {
                throw new \InvalidArgumentException('Localhost / loopback hosts are not allowed for API import.');
            }
            if (filter_var($host, FILTER_VALIDATE_IP) && !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new \InvalidArgumentException('Private or reserved IP addresses are not allowed for API import.');
            }
        }
    }

    private function indexRolesMetadata(array $payload, array &$roleById, array &$deptNameById, array &$desigNameById): void
    {
        $roles = data_get($payload, 'data.roles') ?? data_get($payload, 'roles') ?? [];
        if (!is_array($roles)) {
            return;
        }
        foreach ($roles as $role) {
            if (!is_array($role) || empty($role['id'])) {
                continue;
            }
            $roleById[(int) $role['id']] = $role;
            if (!empty($role['department_id']) && !empty($role['department_name'])) {
                $deptNameById[(int) $role['department_id']] = (string) $role['department_name'];
            }
            if (!empty($role['designation_id']) && !empty($role['designation_name'])) {
                $desigNameById[(int) $role['designation_id']] = (string) $role['designation_name'];
            }
        }
    }

    private function extractEmployeesFromPayload(array $payload): array
    {
        if (array_is_list($payload)) {
            return array_values(array_filter($payload, fn ($r) => is_array($r)));
        }

        $candidates = [
            data_get($payload, 'data.employees'),
            data_get($payload, 'data.users'),
            data_get($payload, 'data.items'),
            data_get($payload, 'data.records'),
            data_get($payload, 'data.rows'),
            data_get($payload, 'data.list'),
            data_get($payload, 'data.result'),
            data_get($payload, 'data.data'),
            data_get($payload, 'employees'),
            data_get($payload, 'users'),
            data_get($payload, 'items'),
            data_get($payload, 'records'),
            data_get($payload, 'rows'),
            data_get($payload, 'list'),
            data_get($payload, 'result'),
            $payload['data'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (!is_array($candidate) || empty($candidate)) {
                continue;
            }
            if (array_is_list($candidate)) {
                $rows = array_values(array_filter($candidate, fn ($r) => is_array($r)));
                if (!empty($rows)) {
                    return $rows;
                }
            }
            // Handle associative maps (e.g. { "1": { ... }, "2": { ... } } from PHP Collection->filter() without ->values())
            $values = array_values($candidate);
            $looksLikeRecordCollection = !empty($values) && is_array($values[0]) && (
                isset($values[0]['email'])
                || isset($values[0]['official_email'])
                || isset($values[0]['name'])
                || isset($values[0]['full_name'])
                || isset($values[0]['employee_code'])
                || isset($values[0]['employeeCode'])
                || isset($values[0]['employee_id'])
                || isset($values[0]['employeeId'])
                || isset($values[0]['emp_code'])
                || isset($values[0]['empCode'])
                || isset($values[0]['employee_no'])
                || isset($values[0]['emp_no'])
            );
            if ($looksLikeRecordCollection) {
                return array_values(array_filter($values, fn ($r) => is_array($r)));
            }
        }

        $dataNode = $payload['data'] ?? null;
        if (is_array($dataNode) && ($this->looksLikeSingleEmployee($dataNode))) {
            return [$dataNode];
        }

        if ($this->looksLikeSingleEmployee($payload)) {
            return [$payload];
        }

        return [];
    }

    private function looksLikeSingleEmployee(array $row): bool
    {
        return !empty($row['email'])
            || !empty($row['official_email'])
            || !empty($row['name'])
            || !empty($row['full_name'])
            || !empty($row['employee_code'])
            || !empty($row['employeeCode'])
            || !empty($row['employee_id'])
            || !empty($row['employeeId'])
            || !empty($row['emp_code'])
            || !empty($row['empCode'])
            || !empty($row['employee_no'])
            || !empty($row['emp_no']);
    }
}
