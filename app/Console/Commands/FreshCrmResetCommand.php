<?php

namespace App\Console\Commands;

use App\Models\LeaveRequest;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class FreshCrmResetCommand extends Command
{
    public const CONFIRM_PHRASE = 'FRESH-CRM';

    protected $signature = 'hrms:fresh-crm
        {--dry-run : Preview row counts across every table without modifying any data}
        {--force : Non-interactive mode (still requires --confirm=FRESH-CRM)}
        {--confirm= : Explicit confirmation token ("FRESH-CRM") required with --force}
        {--seed-admin : Create a fresh default Super Admin (admin@aazovo.com) after wiping so you can log in and run API import from the UI}
        {--clear-queue : Also clear Laravel jobs, job_batches, and failed_jobs tables (off by default)}
        {--clear-attachments : Also delete uploaded leave attachment files from storage (off by default)}';

    protected $description = 'Wipe EVERY application table (including all users, employees, firms, config, payroll, attendance, and sessions) to reset into a totally fresh CRM ready for a new API import';

    public function handle(): int
    {
        $clearQueue = (bool) $this->option('clear-queue');
        $clearAttachments = (bool) $this->option('clear-attachments');
        $seedAdmin = (bool) $this->option('seed-admin');

        // Strictly ordered child -> parent so relational FK constraints pass without disabling FK checks
        $tablesToWipe = [
            // 1. Operational entries
            ['attendance_punches', 'Attendance punch events'],
            ['attendance_records', 'Daily attendance records'],
            ['attendance_regularizations', 'Attendance regularization / exception requests'],
            ['employee_device_mappings', 'Biometric / ZKT device mappings'],
            ['attendance_import_batches', 'ZKT Excel import batches'],
            ['leave_requests', 'Leave applications'],
            ['payroll_adhoc_adjustments', 'Payroll adhoc additions & deductions'],
            ['payroll_items', 'Payroll salary line items'],
            ['payroll_months', 'Payroll month lock & submission states'],
            ['generated_documents', 'Generated employee documents'],
            ['user_notifications', 'In-app notifications'],
            ['audit_logs', 'Security audit logs'],

            // 2. Auth tokens, sessions, preferences & cache
            ['user_device_tokens', 'Mobile Expo push tokens'],
            ['attendance_column_preferences', 'Per-user attendance column prefs'],
            ['personal_access_tokens', 'Web & Mobile Sanctum bearer tokens'],
            ['sessions', 'Active HTTP sessions'],
            ['password_reset_tokens', 'Password reset tokens'],
            ['cache', 'Database cache entries'],
            ['cache_locks', 'Database cache locks'],

            // 3. Employees & Users
            ['employees', 'All employee profiles (API & manual)'],
            ['users', 'All user login accounts (incl. admins & staff)'],

            // 4. Firms, Shifts, Policies, Calendar, Geo-fences, Salary & Templates
            ['policies', 'Attendance policies'],
            ['shifts', 'Work shifts'],
            ['firms', 'Operating firms'],
            ['holidays', 'Holidays'],
            ['weekly_offs', 'Weekly offs'],
            ['geo_fences', 'Office geo-fences'],
            ['salary_structures', 'Salary structures'],
            ['salary_components', 'Salary formula components'],
            ['document_templates', 'Document templates'],
            ['app_settings', 'App settings'],
        ];

        $reportRows = [];
        foreach ($tablesToWipe as [$table, $scope]) {
            $exists = Schema::hasTable($table);
            $count = $exists ? DB::table($table)->count() : 0;
            $reportRows[] = [
                $table,
                $scope,
                $exists ? 'WIPE (DELETE ALL)' : 'SKIP (missing)',
                $count,
            ];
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

        $reportRows[] = [
            'migrations',
            'Laravel schema migration history',
            'PRESERVE',
            Schema::hasTable('migrations') ? DB::table('migrations')->count() : 0,
        ];

        if ($seedAdmin) {
            $reportRows[] = ['users (post-wipe)', 'Fresh bootstrap Super Admin (admin@aazovo.com)', 'CREATE (1 row)', 1];
        }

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
            $this->warn('CRITICAL WARNING: This permanently deletes EVERY record in the database, including ALL users, employees, firms, attendance, leaves, payroll, holidays, settings, and tokens.');
            $answer = trim((string) $this->ask(sprintf('Type %s to confirm complete CRM reset', self::CONFIRM_PHRASE)));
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

        DB::transaction(function () use ($tablesToWipe, $queueTables, $clearQueue, $seedAdmin): void {
            foreach ($tablesToWipe as [$table]) {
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

            if ($seedAdmin) {
                User::create([
                    'name' => 'Super Admin',
                    'email' => 'admin@aazovo.com',
                    'password' => Hash::make('password123'),
                    'role' => 'super_admin',
                    'is_active' => true,
                ]);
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

        $this->info('CRM completely wiped to a fresh database state' . ($seedAdmin ? ' with fresh bootstrap Super Admin (admin@aazovo.com).' : ' (0 users). Ready for new API import.'));

        return self::SUCCESS;
    }
}
