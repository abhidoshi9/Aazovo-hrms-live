<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            if (!Schema::hasColumn('employees', 'external_source')) {
                $table->string('external_source', 40)->nullable()->after('emp_code');
                $table->index('external_source', 'employees_external_source_idx');
            }
            if (!Schema::hasColumn('employees', 'external_id')) {
                $table->unsignedBigInteger('external_id')->nullable()->after('external_source');
                $table->index('external_id', 'employees_external_id_idx');
            }
            if (!Schema::hasColumn('employees', 'external_role_id')) {
                $table->unsignedInteger('external_role_id')->nullable()->after('external_id');
            }
            if (!Schema::hasColumn('employees', 'external_role_name')) {
                $table->string('external_role_name', 120)->nullable()->after('external_role_id');
            }
            if (!Schema::hasColumn('employees', 'external_status')) {
                $table->string('external_status', 40)->nullable()->after('external_role_name');
            }
            if (!Schema::hasColumn('employees', 'job_status')) {
                $table->string('job_status', 60)->nullable()->after('designation');
            }
            if (!Schema::hasColumn('employees', 'employee_type')) {
                $table->string('employee_type', 60)->nullable()->after('job_status');
            }
            if (!Schema::hasColumn('employees', 'experience')) {
                $table->string('experience', 100)->nullable()->after('employee_type');
            }
            if (!Schema::hasColumn('employees', 'mobile_number_code')) {
                $table->string('mobile_number_code', 15)->nullable()->after('phone');
            }
            if (!Schema::hasColumn('employees', 'mobile_number')) {
                $table->string('mobile_number', 30)->nullable()->after('mobile_number_code');
            }
            if (!Schema::hasColumn('employees', 'date_of_birth')) {
                $table->date('date_of_birth')->nullable()->after('joining_date');
            }
            if (!Schema::hasColumn('employees', 'age')) {
                $table->unsignedSmallInteger('age')->nullable()->after('date_of_birth');
            }
            if (!Schema::hasColumn('employees', 'gender')) {
                $table->string('gender', 30)->nullable()->after('age');
            }
            if (!Schema::hasColumn('employees', 'marital_status')) {
                $table->string('marital_status', 30)->nullable()->after('gender');
            }
            if (!Schema::hasColumn('employees', 'blood_group')) {
                $table->string('blood_group', 15)->nullable()->after('marital_status');
            }
            if (!Schema::hasColumn('employees', 'nationality')) {
                $table->string('nationality', 80)->nullable()->after('blood_group');
            }
            if (!Schema::hasColumn('employees', 'emergency_contact_code')) {
                $table->string('emergency_contact_code', 15)->nullable()->after('nationality');
            }
            if (!Schema::hasColumn('employees', 'emergency_contact')) {
                $table->string('emergency_contact', 30)->nullable()->after('emergency_contact_code');
            }
            if (!Schema::hasColumn('employees', 'company_numbers')) {
                $table->json('company_numbers')->nullable()->after('emergency_contact');
            }
            if (!Schema::hasColumn('employees', 'permanent_address')) {
                $table->text('permanent_address')->nullable()->after('location');
            }
            if (!Schema::hasColumn('employees', 'local_address')) {
                $table->text('local_address')->nullable()->after('permanent_address');
            }
            if (!Schema::hasColumn('employees', 'country')) {
                $table->string('country', 80)->nullable()->after('local_address');
            }
            if (!Schema::hasColumn('employees', 'state')) {
                $table->string('state', 80)->nullable()->after('country');
            }
            if (!Schema::hasColumn('employees', 'city')) {
                $table->string('city', 80)->nullable()->after('state');
            }
            if (!Schema::hasColumn('employees', 'reporting_hr_id')) {
                $table->unsignedBigInteger('reporting_hr_id')->nullable()->after('manager');
            }
            if (!Schema::hasColumn('employees', 'reporting_head_ids')) {
                $table->json('reporting_head_ids')->nullable()->after('reporting_hr_id');
            }
            if (!Schema::hasColumn('employees', 'zone_ids')) {
                $table->json('zone_ids')->nullable()->after('reporting_head_ids');
            }
            if (!Schema::hasColumn('employees', 'is_zone_head')) {
                $table->boolean('is_zone_head')->default(false)->after('zone_ids');
            }
            if (!Schema::hasColumn('employees', 'profile_color')) {
                $table->string('profile_color', 30)->nullable()->after('avatar');
            }
            if (!Schema::hasColumn('employees', 'onboarding_checklist')) {
                $table->json('onboarding_checklist')->nullable()->after('monthly_sample');
            }
            if (!Schema::hasColumn('employees', 'exit_clearance')) {
                $table->json('exit_clearance')->nullable()->after('onboarding_checklist');
            }
            if (!Schema::hasColumn('employees', 'bank_details')) {
                $table->json('bank_details')->nullable()->after('exit_clearance');
            }
            if (!Schema::hasColumn('employees', 'assigned_assets')) {
                $table->json('assigned_assets')->nullable()->after('bank_details');
            }
            if (!Schema::hasColumn('employees', 'user_documents')) {
                $table->json('user_documents')->nullable()->after('assigned_assets');
            }
            if (!Schema::hasColumn('employees', 'external_metadata')) {
                $table->json('external_metadata')->nullable()->after('user_documents');
            }
            if (!Schema::hasColumn('employees', 'last_synced_at')) {
                $table->timestamp('last_synced_at')->nullable()->after('external_metadata');
            }
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            if (Schema::hasColumn('employees', 'external_source')) {
                $table->dropIndex('employees_external_source_idx');
            }
            if (Schema::hasColumn('employees', 'external_id')) {
                $table->dropIndex('employees_external_id_idx');
            }

            $columns = [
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
                'profile_color',
                'onboarding_checklist',
                'exit_clearance',
                'bank_details',
                'assigned_assets',
                'user_documents',
                'external_metadata',
                'last_synced_at',
            ];

            foreach ($columns as $col) {
                if (Schema::hasColumn('employees', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
