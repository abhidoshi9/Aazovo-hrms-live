<?php

namespace App\Console\Commands;

use App\Models\AttendanceColumnPreference;
use App\Models\AttendanceImportBatch;
use App\Models\AttendancePunch;
use App\Models\AttendanceRecord;
use App\Models\AttendanceRegularization;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\EmployeeDeviceMapping;
use App\Models\GeneratedDocument;
use App\Models\LeaveRequest;
use App\Models\PayrollItem;
use App\Models\PayrollMonth;
use App\Models\User;
use App\Models\UserDeviceToken;
use App\Models\UserNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class ClearCrmEntriesCommand extends Command
{
    public const CONFIRM_PHRASE = 'CLEAR-CRM';

    protected $signature = 'hrms:clear-crm-entries
        {--dry-run : Show row counts across every table without modifying any data}
        {--force : Non-interactive mode (still requires --confirm=CLEAR-CRM for deliberate execution)}
        {--confirm= : Explicit confirmation token ("CLEAR-CRM") required with --force}
        {--clear-queue : Also clear Laravel jobs, job_batches, and failed_jobs tables (off by default)}
        {--clear-attachments : Also delete uploaded leave attachment files from storage (off by default)}';

    protected $description = 'Clear operational CRM entries (all employees) and non-API demo accounts while preserving API-imported users, Super Admins, and core config';

    public function handle(): int
    {
        $superAdminIds = User::where('role', 'super_admin')->pluck('id')->all();
        $apiEmployeeIds = Employee::where('external_source', 'aazovo_api')->pluck('id')->all();
        $apiUserIds = Employee::where('external_source', 'aazovo_api')
            ->whereNotNull('user_id')
            ->pluck('user_id')
            ->all();

        $keepUserIds = array_values(array_unique(array_merge($superAdminIds, $apiUserIds)));

        $keepEmployeeIds = Employee::where(function ($q) use ($superAdminIds) {
            $q->where('external_source', 'aazovo_api');
            if (!empty($superAdminIds)) {
                $q->orWhereIn('user_id', $superAdminIds);
            }
        })->pluck('id')->all();

        $nonApiEmployeesQuery = empty($keepEmployeeIds)
            ? Employee::query()
            : Employee::whereNotIn('id', $keepEmployeeIds);

        $nonApiUsersQuery = empty($keepUserIds)
            ? User::query()
            : User::whereNotIn('id', $keepUserIds);

        $orphanedMappingsQuery = empty($keepEmployeeIds)
            ? EmployeeDeviceMapping::query()
            : EmployeeDeviceMapping::whereNotIn('employee_id', $keepEmployeeIds);

        $deletedUserEmails = (clone $nonApiUsersQuery)->pluck('email')->filter()->values()->all();

        $deviceTokensToDelete = empty($keepUserIds)
            ? UserDeviceToken::count()
            : UserDeviceToken::whereNotIn('user_id', $keepUserIds)->count();

        $colPrefsToDelete = empty($keepUserIds)
            ? AttendanceColumnPreference::count()
            : AttendanceColumnPreference::whereNotIn('user_id', $keepUserIds)->count();

        $accessTokensToDelete = Schema::hasTable('personal_access_tokens')
            ? (empty($keepUserIds)
                ? DB::table('personal_access_tokens')->where('tokenable_type', User::class)->count()
                : DB::table('personal_access_tokens')
                    ->where('tokenable_type', User::class)
                    ->whereNotIn('tokenable_id', $keepUserIds)
                    ->count())
            : 0;

        $sessionsToDelete = Schema::hasTable('sessions')
            ? (empty($keepUserIds)
                ? DB::table('sessions')->count()
                : DB::table('sessions')
                    ->where(function ($q) use ($keepUserIds) {
                        $q->whereNull('user_id')->orWhereNotIn('user_id', $keepUserIds);
                    })
                    ->count())
            : 0;

        $passwordResetsToDelete = (Schema::hasTable('password_reset_tokens') && !empty($deletedUserEmails))
            ? DB::table('password_reset_tokens')->whereIn('email', $deletedUserEmails)->count()
            : 0;

        $clearQueue = (bool) $this->option('clear-queue');
        $jobsCount = Schema::hasTable('jobs') ? DB::table('jobs')->count() : 0;
        $jobBatchesCount = Schema::hasTable('job_batches') ? DB::table('job_batches')->count() : 0;
        $failedJobsCount = Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0;

        $clearAttachments = (bool) $this->option('clear-attachments');
        $attachmentsCount = LeaveRequest::whereNotNull('attachment_path')->count();

        $reportRows = [
            // Operational entries cleared across ALL employees (including API employees)
            ['attendance_punches', 'Operational (ALL employees incl. API)', 'DELETE', AttendancePunch::count()],
            ['attendance_records', 'Operational (ALL employees incl. API)', 'DELETE', AttendanceRecord::count()],
            ['attendance_regularizations', 'Operational (ALL employees incl. API)', 'DELETE', AttendanceRegularization::count()],
            ['leave_requests', 'Operational (ALL employees incl. API)', 'DELETE', LeaveRequest::count()],
            ['payroll_items', 'Operational (ALL employees incl. API)', 'DELETE', PayrollItem::count()],
            ['payroll_months', 'Operational (ALL months)', 'DELETE', PayrollMonth::count()],
            ['attendance_import_batches', 'Operational (ALL batches)', 'DELETE', AttendanceImportBatch::count()],
            ['generated_documents', 'Operational (ALL employees incl. API)', 'DELETE', GeneratedDocument::count()],
            ['user_notifications', 'Operational (ALL users)', 'DELETE', UserNotification::count()],
            ['audit_logs', 'Operational (ALL logs)', 'DELETE', AuditLog::count()],

            // Non-API / demo accounts and orphaned auth/mapping data
            ['employee_device_mappings', 'Non-API / orphaned mappings only', 'DELETE', (clone $orphanedMappingsQuery)->count()],
            ['employees', 'Non-API demo/manual accounts only', 'DELETE', (clone $nonApiEmployeesQuery)->count()],
            ['users', 'Non-API demo/manual accounts only', 'DELETE', (clone $nonApiUsersQuery)->count()],
            ['user_device_tokens', 'Non-API / deleted user tokens only', 'DELETE', $deviceTokensToDelete],
            ['attendance_column_preferences', 'Non-API / deleted user prefs only', 'DELETE', $colPrefsToDelete],
            ['personal_access_tokens', 'Non-API / deleted user Sanctum tokens', 'DELETE', $accessTokensToDelete],
            ['sessions', 'Guest & deleted user sessions only', 'DELETE', $sessionsToDelete],
            ['password_reset_tokens', 'Deleted user email tokens only', 'DELETE', $passwordResetsToDelete],

            // Optional queue tables (preserved unless --clear-queue is passed)
            ['jobs', 'Queue table (opt-in --clear-queue)', $clearQueue ? 'DELETE' : 'PRESERVE (default)', $jobsCount],
            ['job_batches', 'Queue batches (opt-in --clear-queue)', $clearQueue ? 'DELETE' : 'PRESERVE (default)', $jobBatchesCount],
            ['failed_jobs', 'Failed jobs (opt-in --clear-queue)', $clearQueue ? 'DELETE' : 'PRESERVE (default)', $failedJobsCount],

            // Optional files on disk (preserved unless --clear-attachments is passed)
            ['leave-attachments (files)', 'Stored files (opt-in --clear-attachments)', $clearAttachments ? 'DELETE FILES' : 'PRESERVE FILES (default)', $attachmentsCount],

            // Preserved API accounts, profiles, Super Admins, & master config
            ['employees (external_source=aazovo_api)', 'API employee profiles & details', 'PRESERVE', count($apiEmployeeIds)],
            ['users (API-linked + super_admin)', 'API login accounts & Super Admins', 'PRESERVE', count($keepUserIds)],
        ];

        $this->table(['Table / Resource', 'Scope / Owner Impact', 'Action', 'Rows'], $reportRows);

        if ($this->option('dry-run')) {
            $this->info('Dry run complete. No database records or files were modified.');

            return self::SUCCESS;
        }

        if ($this->option('force')) {
            $providedConfirm = trim((string) $this->option('confirm'));
            if ($providedConfirm !== self::CONFIRM_PHRASE) {
                $this->error(sprintf(
                    'Deliberate confirmation required: --force alone cannot bypass destruction checks. Re-run with --force --confirm=%s (or run interactively).',
                    self::CONFIRM_PHRASE
                ));

                return self::FAILURE;
            }
        } else {
            $this->warn('WARNING: This permanently deletes all operational CRM entries (even for API-imported employees) and removes non-API demo accounts.');
            $answer = trim((string) $this->ask(sprintf('Type %s to confirm execution', self::CONFIRM_PHRASE)));
            if ($answer !== self::CONFIRM_PHRASE) {
                $this->warn('Confirmation phrase did not match. Aborted without modifying data.');

                return self::FAILURE;
            }
        }

        $attachmentPaths = [];
        if ($clearAttachments) {
            $attachmentPaths = LeaveRequest::whereNotNull('attachment_path')
                ->pluck('attachment_path')
                ->filter()
                ->values()
                ->all();
        }

        DB::transaction(function () use ($keepEmployeeIds, $keepUserIds, $deletedUserEmails, $clearQueue): void {
            // 1. Operational CRM entries across ALL employees (including API employees)
            AttendancePunch::query()->delete();
            AttendanceRecord::query()->delete();
            AttendanceRegularization::query()->delete();
            LeaveRequest::query()->delete();
            PayrollItem::query()->delete();
            PayrollMonth::query()->delete();
            AttendanceImportBatch::query()->delete();
            GeneratedDocument::query()->delete();
            UserNotification::query()->delete();
            AuditLog::query()->delete();

            // 2. Queue tables only when explicitly requested
            if ($clearQueue) {
                if (Schema::hasTable('jobs')) {
                    DB::table('jobs')->delete();
                }
                if (Schema::hasTable('job_batches')) {
                    DB::table('job_batches')->delete();
                }
                if (Schema::hasTable('failed_jobs')) {
                    DB::table('failed_jobs')->delete();
                }
            }

            // 3. Remove orphaned mappings & non-API employees (preserve aazovo_api + super_admin employee rows)
            if (empty($keepEmployeeIds)) {
                EmployeeDeviceMapping::query()->delete();
                Employee::query()->delete();
            } else {
                EmployeeDeviceMapping::whereNotIn('employee_id', $keepEmployeeIds)->delete();
                Employee::whereNotIn('id', $keepEmployeeIds)->delete();
            }

            // 4. Remove auth/session artifacts & non-API users (preserve API users & super_admin accounts)
            if (empty($keepUserIds)) {
                UserDeviceToken::query()->delete();
                AttendanceColumnPreference::query()->delete();
                if (Schema::hasTable('personal_access_tokens')) {
                    DB::table('personal_access_tokens')->where('tokenable_type', User::class)->delete();
                }
                if (Schema::hasTable('sessions')) {
                    DB::table('sessions')->delete();
                }
                User::query()->delete();
            } else {
                UserDeviceToken::whereNotIn('user_id', $keepUserIds)->delete();
                AttendanceColumnPreference::whereNotIn('user_id', $keepUserIds)->delete();
                if (Schema::hasTable('personal_access_tokens')) {
                    DB::table('personal_access_tokens')
                        ->where('tokenable_type', User::class)
                        ->whereNotIn('tokenable_id', $keepUserIds)
                        ->delete();
                }
                if (Schema::hasTable('sessions')) {
                    DB::table('sessions')
                        ->where(function ($q) use ($keepUserIds) {
                            $q->whereNull('user_id')->orWhereNotIn('user_id', $keepUserIds);
                        })
                        ->delete();
                }
                User::whereNotIn('id', $keepUserIds)->delete();
            }

            if (!empty($deletedUserEmails) && Schema::hasTable('password_reset_tokens')) {
                DB::table('password_reset_tokens')->whereIn('email', $deletedUserEmails)->delete();
            }
        });

        if ($clearAttachments && !empty($attachmentPaths)) {
            foreach ($attachmentPaths as $path) {
                $clean = ltrim((string) $path, '/');
                if ($clean === '' || str_contains($clean, '..')) {
                    continue;
                }
                Storage::disk('local')->delete($clean);
                Storage::disk('public')->delete($clean);
            }
        }

        $this->info('CRM operational entries cleared. API-imported users, employee profiles, Super Admins, and master configuration preserved.');

        return self::SUCCESS;
    }
}
