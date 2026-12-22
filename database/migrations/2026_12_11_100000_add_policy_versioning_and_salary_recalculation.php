<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('policies')) {
            Schema::table('policies', function (Blueprint $table) {
                if (!Schema::hasColumn('policies', 'applicability')) {
                    $table->string('applicability', 20)->default('all')->after('min_ot_mins');
                }
                if (!Schema::hasColumn('policies', 'effective_from')) {
                    $table->date('effective_from')->nullable()->after('applicability');
                }
                if (!Schema::hasColumn('policies', 'created_by')) {
                    $table->foreignId('created_by')->nullable()->after('effective_from')->constrained('users')->nullOnDelete();
                }
                if (!Schema::hasColumn('policies', 'updated_by')) {
                    $table->foreignId('updated_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
                }
            });
        }

        if (!Schema::hasTable('policy_versions')) {
            Schema::create('policy_versions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('policy_id')->constrained('policies')->cascadeOnDelete();
                $table->unsignedInteger('version_number')->default(1);
                $table->string('name');
                $table->foreignId('shift_id')->nullable()->constrained('shifts')->nullOnDelete();
                $table->integer('late_grace')->default(15);
                $table->integer('early_grace')->default(0);
                $table->decimal('half_day_hours', 5, 2)->default(4.00);
                $table->decimal('full_day_hours', 5, 2)->default(8.00);
                $table->integer('ot_grace')->default(30);
                $table->integer('min_ot_mins')->default(0);
                $table->string('applicability', 20)->default('all'); // all | selected
                $table->date('effective_from')->index();
                $table->json('employee_ids')->nullable();
                $table->json('snapshot')->nullable();
                $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('change_note')->nullable();
                $table->timestamps();

                $table->index(['policy_id', 'effective_from']);
            });
        }

        if (!Schema::hasTable('policy_assignments')) {
            Schema::create('policy_assignments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('policy_id')->constrained('policies')->cascadeOnDelete();
                $table->foreignId('policy_version_id')->nullable()->constrained('policy_versions')->nullOnDelete();
                $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
                $table->date('effective_from')->index();
                $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['employee_id', 'effective_from']);
            });
        }

        if (Schema::hasTable('payroll_adhoc_adjustments')) {
            Schema::table('payroll_adhoc_adjustments', function (Blueprint $table) {
                if (!Schema::hasColumn('payroll_adhoc_adjustments', 'source')) {
                    $table->string('source', 40)->default('manual')->after('notes');
                }
                if (!Schema::hasColumn('payroll_adhoc_adjustments', 'status')) {
                    $table->string('status', 30)->default('approved')->after('source');
                }
                if (!Schema::hasColumn('payroll_adhoc_adjustments', 'authorized_by')) {
                    $table->foreignId('authorized_by')->nullable()->after('status')->constrained('users')->nullOnDelete();
                }
                if (!Schema::hasColumn('payroll_adhoc_adjustments', 'authorized_at')) {
                    $table->dateTime('authorized_at')->nullable()->after('authorized_by');
                }
            });
        }

        if (!Schema::hasTable('payroll_recalculation_logs')) {
            Schema::create('payroll_recalculation_logs', function (Blueprint $table) {
                $table->id();
                $table->string('month', 7)->index();
                $table->foreignId('policy_id')->nullable()->constrained('policies')->nullOnDelete();
                $table->foreignId('policy_version_id')->nullable()->constrained('policy_versions')->nullOnDelete();
                $table->foreignId('employee_id')->nullable()->constrained('employees')->nullOnDelete();
                $table->string('status', 30)->default('pending'); // pending | recalculated | arrears_generated | dismissed
                $table->boolean('is_paid_snapshot')->default(false);
                $table->decimal('previous_net_payable', 12, 2)->default(0);
                $table->decimal('new_net_payable', 12, 2)->nullable();
                $table->decimal('delta_amount', 12, 2)->default(0);
                $table->json('old_snapshot')->nullable();
                $table->json('new_snapshot')->nullable();
                $table->foreignId('adhoc_adjustment_id')->nullable()->constrained('payroll_adhoc_adjustments')->nullOnDelete();
                $table->string('arrears_month', 7)->nullable();
                $table->foreignId('recalculated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->dateTime('recalculated_at')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['month', 'employee_id', 'status']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_recalculation_logs');
        Schema::dropIfExists('policy_assignments');
        Schema::dropIfExists('policy_versions');
    }
};
