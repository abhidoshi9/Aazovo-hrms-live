<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('payroll_adhoc_adjustments')) {
            Schema::create('payroll_adhoc_adjustments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
                $table->string('month', 7)->index();
                $table->string('type', 20)->default('addition'); // addition | deduction
                $table->string('reason');
                $table->decimal('amount', 12, 2);
                $table->string('notes')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['month', 'employee_id']);
            });
        }

        if (Schema::hasTable('attendance_records') && !Schema::hasColumn('attendance_records', 'manual_override')) {
            Schema::table('attendance_records', function (Blueprint $table) {
                $table->boolean('manual_override')->default(false);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_adhoc_adjustments');
    }
};
