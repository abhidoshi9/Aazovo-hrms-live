<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Add role & is_active to users
        Schema::table('users', function (Blueprint $table) {
            $table->string('role')->default('employee')->after('password');
            $table->boolean('is_active')->default(true)->after('role');
        });

        // 2. Firms
        Schema::create('firms', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('code')->nullable();
            $table->string('location')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // 3. Shifts
        Schema::create('shifts', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->string('start_time', 10);
            $table->string('end_time', 10);
            $table->timestamps();
        });

        // 4. Policies
        Schema::create('policies', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->foreignId('shift_id')->constrained('shifts')->cascadeOnDelete();
            $table->integer('late_grace')->default(10);
            $table->integer('early_grace')->default(10);
            $table->decimal('half_day_hours', 4, 2)->default(4);
            $table->decimal('full_day_hours', 4, 2)->default(8);
            $table->integer('ot_grace')->default(15);
            $table->integer('min_ot_mins')->default(30);
            $table->timestamps();
        });

        // 5. Employees
        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->string('emp_code')->unique();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            $table->string('designation');
            $table->string('department');
            $table->string('location');
            $table->foreignId('firm_id')->constrained('firms')->cascadeOnDelete();
            $table->decimal('salary', 12, 2)->default(0);
            $table->date('joining_date')->nullable();
            $table->string('manager')->nullable();
            $table->boolean('geo_enabled')->default(true);
            $table->foreignId('policy_id')->nullable()->constrained('policies')->nullOnDelete();
            $table->foreignId('shift_id')->nullable()->constrained('shifts')->nullOnDelete();
            $table->string('punch_in', 10)->nullable();
            $table->string('punch_out', 10)->nullable();
            $table->string('source')->default('Web');
            $table->string('geo_status')->default('Inside fence');
            $table->json('monthly_sample')->nullable();
            $table->timestamps();
        });

        // 6. Weekly offs
        Schema::create('weekly_offs', function (Blueprint $table) {
            $table->id();
            $table->unsignedTinyInteger('day_of_week'); // 0 = Sunday, 1 = Monday, ...
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // 7. Holidays
        Schema::create('holidays', function (Blueprint $table) {
            $table->id();
            $table->string('code')->nullable();
            $table->string('name');
            $table->date('date');
            $table->string('applies_to')->default('all'); // 'all' or firm name
            $table->timestamps();
        });

        // 8. Geo-fences
        Schema::create('geo_fences', function (Blueprint $table) {
            $table->id();
            $table->string('code')->nullable();
            $table->string('name');
            $table->string('location');
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->integer('radius')->default(150); // meters
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // 9. App settings
        Schema::create('app_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->timestamps();
        });

        // 10. Attendance Records
        Schema::create('attendance_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->date('date');
            $table->string('punch_in', 10)->nullable();
            $table->string('punch_out', 10)->nullable();
            $table->integer('worked_mins')->default(0);
            $table->decimal('worked_hours', 5, 2)->default(0);
            $table->integer('late_mins')->default(0);
            $table->integer('early_mins')->default(0);
            $table->integer('ot_mins')->default(0);
            $table->string('status')->default('Absent');
            $table->string('code', 10)->default('A');
            $table->string('pill_class')->default('pill-absent');
            $table->string('source')->default('Web');
            $table->string('geo_status')->default('Inside fence');
            $table->string('shift_time')->nullable();
            $table->boolean('is_holiday')->default(false);
            $table->boolean('is_weekly_off')->default(false);
            $table->boolean('is_on_leave')->default(false);
            $table->boolean('is_half_day')->default(false);
            $table->boolean('is_absent')->default(false);
            $table->boolean('is_msp')->default(false);
            $table->boolean('is_present')->default(false);
            $table->string('leave_reason')->nullable();
            $table->string('holiday_name')->nullable();
            $table->unique(['employee_id', 'date']);
            $table->timestamps();
        });

        // 11. Attendance Punches
        Schema::create('attendance_punches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->dateTime('punch_time');
            $table->enum('type', ['in', 'out']);
            $table->string('source')->default('Web');
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('geo_status')->default('Inside fence');
            $table->string('ip_address')->nullable();
            $table->timestamps();
        });

        // 12. Leave Requests
        Schema::create('leave_requests', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->date('from_date');
            $table->date('to_date');
            $table->boolean('half_day')->default(false);
            $table->string('half_day_type')->nullable(); // 'first_half', 'second_half'
            $table->text('reason');
            $table->enum('status', ['Pending', 'Approved', 'Rejected'])->default('Pending');
            $table->boolean('notified')->default(false);
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('reviewed_at')->nullable();
            $table->text('remarks')->nullable();
            $table->timestamps();
        });

        // 13. Attendance Regularization Requests (AR)
        Schema::create('attendance_regularizations', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->date('date');
            $table->string('req_in', 10)->nullable();
            $table->string('req_out', 10)->nullable();
            $table->text('reason');
            $table->enum('status', ['Pending', 'Approved', 'Rejected'])->default('Pending');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('reviewed_at')->nullable();
            $table->text('remarks')->nullable();
            $table->timestamps();
        });

        // 14. Salary Components
        Schema::create('salary_components', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->enum('type', ['earning', 'deduction']);
            $table->string('formula');
            $table->string('applies_to')->default('all');
            $table->integer('order_index')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // 15. Payroll Months
        Schema::create('payroll_months', function (Blueprint $table) {
            $table->id();
            $table->string('month', 7)->unique(); // 'YYYY-MM'
            $table->boolean('attendance_submitted')->default(false);
            $table->boolean('payroll_run')->default(false);
            $table->boolean('finalized')->default(false);
            $table->boolean('locked')->default(false);
            $table->dateTime('attendance_submitted_at')->nullable();
            $table->dateTime('payroll_run_at')->nullable();
            $table->dateTime('finalized_at')->nullable();
            $table->timestamps();
        });

        // 16. Payroll Items
        Schema::create('payroll_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_month_id')->constrained('payroll_months')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->decimal('base_salary', 12, 2)->default(0);
            $table->integer('total_days')->default(0);
            $table->integer('working_days')->default(0);
            $table->decimal('days_worked', 5, 2)->default(0);
            $table->integer('holidays_count')->default(0);
            $table->integer('weekly_off_count')->default(0);
            $table->decimal('lwp_days', 5, 2)->default(0);
            $table->decimal('absent_days', 5, 2)->default(0);
            $table->integer('half_days')->default(0);
            $table->integer('late_mins')->default(0);
            $table->decimal('late_deduction', 12, 2)->default(0);
            $table->integer('early_mins')->default(0);
            $table->decimal('early_deduction', 12, 2)->default(0);
            $table->integer('ot_mins')->default(0);
            $table->decimal('ot_pay', 12, 2)->default(0);
            $table->decimal('gross_earnings', 12, 2)->default(0);
            $table->decimal('other_deductions', 12, 2)->default(0);
            $table->decimal('total_deductions', 12, 2)->default(0);
            $table->decimal('net_payable', 12, 2)->default(0);
            $table->json('component_values')->nullable();
            $table->unique(['payroll_month_id', 'employee_id']);
            $table->timestamps();
        });

        // 17. Document Templates
        Schema::create('document_templates', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->string('type'); // salary_slip, offer_letter
            $table->string('applies_to')->default('all');
            $table->longText('body');
            $table->timestamps();
        });

        // 18. Generated Documents
        Schema::create('generated_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('template_id')->constrained('document_templates')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->string('month', 7)->nullable();
            $table->string('title');
            $table->longText('rendered_html');
            $table->foreignId('generated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // 19. Attendance Column Preferences
        Schema::create('attendance_column_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->json('columns_config');
            $table->timestamps();
        });

        // 20. Audit Logs
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('user_name')->default('System');
            $table->string('action');
            $table->string('category')->default('General');
            $table->text('details');
            $table->json('before_changes')->nullable();
            $table->json('after_changes')->nullable();
            $table->string('ip_address')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('attendance_column_preferences');
        Schema::dropIfExists('generated_documents');
        Schema::dropIfExists('document_templates');
        Schema::dropIfExists('payroll_items');
        Schema::dropIfExists('payroll_months');
        Schema::dropIfExists('salary_components');
        Schema::dropIfExists('attendance_regularizations');
        Schema::dropIfExists('leave_requests');
        Schema::dropIfExists('attendance_punches');
        Schema::dropIfExists('attendance_records');
        Schema::dropIfExists('app_settings');
        Schema::dropIfExists('geo_fences');
        Schema::dropIfExists('holidays');
        Schema::dropIfExists('weekly_offs');
        Schema::dropIfExists('employees');
        Schema::dropIfExists('policies');
        Schema::dropIfExists('shifts');
        Schema::dropIfExists('firms');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['role', 'is_active']);
        });
    }
};
