<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leave_requests', function (Blueprint $table) {
            if (!Schema::hasColumn('leave_requests', 'is_paid')) {
                $table->boolean('is_paid')->default(false)->after('half_day_type');
            }
            if (!Schema::hasColumn('leave_requests', 'paid_leave_reason')) {
                $table->string('paid_leave_reason')->nullable()->after('is_paid');
            }
        });
    }

    public function down(): void
    {
        Schema::table('leave_requests', function (Blueprint $table) {
            if (Schema::hasColumn('leave_requests', 'paid_leave_reason')) {
                $table->dropColumn('paid_leave_reason');
            }
            if (Schema::hasColumn('leave_requests', 'is_paid')) {
                $table->dropColumn('is_paid');
            }
        });
    }
};
