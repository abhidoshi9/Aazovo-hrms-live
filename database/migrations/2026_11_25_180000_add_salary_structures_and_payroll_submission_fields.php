<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('salary_structures', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_statutory')->default(true);
            $table->json('rules')->nullable();
            $table->json('components');
            $table->timestamps();
        });

        Schema::table('employees', function (Blueprint $table) {
            if (!Schema::hasColumn('employees', 'salary_structure_id')) {
                $table->foreignId('salary_structure_id')
                    ->nullable()
                    ->after('salary')
                    ->constrained('salary_structures')
                    ->nullOnDelete();
            }
        });

        Schema::table('payroll_months', function (Blueprint $table) {
            if (!Schema::hasColumn('payroll_months', 'submitted_firm_ids')) {
                $table->json('submitted_firm_ids')->nullable()->after('locked');
            }
            if (!Schema::hasColumn('payroll_months', 'submitted_employee_ids')) {
                $table->json('submitted_employee_ids')->nullable()->after('submitted_firm_ids');
            }
            if (!Schema::hasColumn('payroll_months', 'attendance_preview_rows')) {
                $table->json('attendance_preview_rows')->nullable()->after('submitted_employee_ids');
            }
        });
    }

    public function down(): void
    {
        Schema::table('payroll_months', function (Blueprint $table) {
            $cols = array_filter(
                ['submitted_firm_ids', 'submitted_employee_ids', 'attendance_preview_rows'],
                fn($c) => Schema::hasColumn('payroll_months', $c)
            );
            if (!empty($cols)) {
                $table->dropColumn(array_values($cols));
            }
        });

        Schema::table('employees', function (Blueprint $table) {
            if (Schema::hasColumn('employees', 'salary_structure_id')) {
                $table->dropConstrainedForeignId('salary_structure_id');
            }
        });

        Schema::dropIfExists('salary_structures');
    }
};
