<?php

namespace App\Console\Commands;

use App\Models\Employee;
use App\Models\Firm;
use App\Models\LeaveRequest;
use App\Models\Policy;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class WipeDatabaseKeepUsersCommand extends Command
{
    public const CONFIRM_PHRASE = 'WIPE-KEEP-USERS';

    protected $signature = 'hrms:wipe-keep-users
        {--dry-run : Preview row counts and actions without modifying any data}
        {--force : Non-interactive mode (still requires --confirm=WIPE-KEEP-USERS)}
        {--confirm= : Explicit confirmation token ("WIPE-KEEP-USERS") required with --force}
        {--clear-queue : Also clear Laravel jobs, job_batches, and failed_jobs tables (off by default)}
        {--clear-attachments : Also delete uploaded leave attachment files from storage (off by default)}';

    protected $description = 'Wipe all operational, auth/session, and configuration tables while strictly keeping users, employees, and minimum FK parents (firms, shifts, policies)';

    public function handle(): int
    {
        $clearQueue = (bool) $this->option('clear-queue');
        $clearAttachments = (bool) $this->option('clear-attachments');

        $wipeTables = [
            // Operational attendance, leaves, payroll, documents, notifications & audit
            ['attendance_punches', 'Operational attendance punches'],
            ['attendance_records', 'Operational daily attendance records'],
            ['attendance_regularizations', 'Operational regularization & exception requests'],
            ['attendance_import_batches', 'ZKT Excel import batches'],
            ['employee_device_mappings', 'Biometric/ZKT employee device mappings'],
            ['leave_requests', 'Leave applications'],
            ['payroll_adhoc_adjustments', 'Payroll adhoc additions & deductions'],
            ['payroll_items', 'Payroll monthly salary line items'],
            ['payroll_months', 'Payroll month lock & submission states'],
            ['generated_documents', 'Generated employee documents'],
            ['user_notifications', 'In-app notifications'],
            ['audit_logs', 'Security audit trail logs'],

            // Configuration, calendar, geo-fence & salary customization tables
            ['holidays', 'Holiday calendar entries'],
            ['weekly_offs', 'Weekly off configuration'],
            ['geo_fences', 'Office geo-fence perimeters'],
            ['salary_structures', 'Salary structures (custom & preset)'],
            ['salary_components', 'Salary formula components'],
            ['document_templates', 'Document studio templates'],
            ['app_settings', 'Attendance & payroll app settings'],

            // Auth tokens, push device tokens, sessions, column prefs & cache
            ['user_device_tokens', 'Mobile Expo push device tokens'],
            ['attendance_column_preferences', 'Per-user attendance table column prefs'],
            ['personal_access_tokens', 'Web & Mobile Sanctum bearer tokens'],
            ['sessions', 'Active HTTP sessions'],
            ['password_reset_tokens', 'Password reset tokens'],
            ['cache', 'Laravel database cache entries'],
            ['cache_locks', 'Laravel cache locks'],
        ];

        $reportRows = [];
        foreach ($wipeTables as [$table, $scope]) {
            $count = Schema::hasTable($table) ? DB::table($table)->count() : 0;
            $status = Schema::hasTable($table) ? 'WIPE (DELETE ALL)' : 'SKIP (table missing)';
            $reportRows[] = [$table, $scope, $status, $count];
        }

        $queueTables = [
            ['jobs', 'Queued background jobs (opt-in --clear-queue)'],
            ['job_batches', 'Job batches (opt-in --clear-queue)'],
            ['failed_jobs', 'Failed jobs (opt-in --clear-queue)'],
        ];
        foreach ($queueTables as [$table, $scope]) {
            $count = Schema::hasTable($table) ? DB::table($table)->count() : 0;
            $reportRows[] = [
                $table,
                $scope,
                $clearQueue ? 'WIPE (DELETE ALL)' : 'PRESERVE (default)',
                $count,
            ];
        }

        $attachmentsCount = Schema::hasTable('leave_requests')
            ? LeaveRequest::whereNotNull('attachment_path')->count()
            : 0;
        $reportRows[] = [
            'leave-attachments (disk)',
            'Stored attachment files (opt-in --clear-attachments)',
            $clearAttachments ? 'DELETE FILES' : 'PRESERVE FILES (default)',
            $attachmentsCount,
        ];

        $reportRows[] = ['users', 'User login accounts', 'PRESERVE ALL', Schema::hasTable('users') ? User::count() : 0];
        $reportRows[] = ['employees', 'Employee profiles (salary_structure_id nulled)', 'PRESERVE ALL', Schema::hasTable('employees') ? Employee::count() : 0];
        $reportRows[] = ['firms', 'Minimum FK parent for employees.firm_id', 'PRESERVE ALL', Schema::hasTable('firms') ? Firm::count() : 0];
        $reportRows[] = ['shifts', 'Minimum FK parent for employees.shift_id / policies', 'PRESERVE ALL', Schema::hasTable('shifts') ? Shift::count() : 0];
        $reportRows[] = ['policies', 'Minimum FK parent for employees.policy_id', 'PRESERVE ALL', Schema::hasTable('policies') ? Policy::count() : 0];

        $this->table(['Table / Resource', 'Scope', 'Action', 'Rows'], $reportRows);

        if ($this->option('dry-run')) {
            $this->info('Dry run complete. Zero database records or files were modified.');

            return self::SUCCESS;
        }

        if ($this->option('force')) {
            $providedConfirm = trim((string) $this->option('confirm'));
            if ($providedConfirm !== self::CONFIRM_PHRASE) {
                $this->error(sprintf(
                    'Deliberate confirmation required: pass --force --confirm=%s (or run interactively).',
                    self::CONFIRM_PHRASE
                ));

                return self::FAILURE;
            }
        } else {
            $this->warn('WARNING: This permanently wipes EVERY operational, configuration, session/token, holiday, geo-fence, salary structure, and audit table — keeping strictly users, employees, and minimum FK parents (firms, shifts, policies).');
            $answer = trim((string) $this->ask(sprintf('Type %s to confirm full wipeout', self::CONFIRM_PHRASE)));
            if ($answer !== self::CONFIRM_PHRASE) {
                $this->warn('Confirmation phrase did not match. Aborted without modifying data.');

                return self::FAILURE;
            }
        }

        $attachmentPaths = [];
        if ($clearAttachments && Schema::hasTable('leave_requests')) {
            $attachmentPaths = LeaveRequest::whereNotNull('attachment_path')
                ->pluck('attachment_path')
                ->filter()
                ->values()
                ->all();
        }

        DB::transaction(function () use ($wipeTables, $queueTables, $clearQueue): void {
            if (Schema::hasTable('employees') && Schema::hasColumn('employees', 'salary_structure_id')) {
                DB::table('employees')->update(['salary_structure_id' => null]);
            }

            foreach ($wipeTables as [$table]) {
                if (Schema::hasTable($table)) {
                    DB::table($table)->delete();
                }
            }

            if ($clearQueue) {
                foreach ($queueTables as [$table]) {
                    if (Schema::hasTable($table)) {
                        DB::table($table)->delete();
                    }
                }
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

        $this->info('Database wiped cleanly. Users, employee profiles, and minimum FK tables (firms, shifts, policies) were preserved.');

        return self::SUCCESS;
    }
}
