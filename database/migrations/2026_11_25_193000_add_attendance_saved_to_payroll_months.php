<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payroll_months', function (Blueprint $table) {
            if (!Schema::hasColumn('payroll_months', 'attendance_saved')) {
                $table->boolean('attendance_saved')->default(false)->after('attendance_submitted');
            }
        });
    }

    public function down(): void
    {
        Schema::table('payroll_months', function (Blueprint $table) {
            if (Schema::hasColumn('payroll_months', 'attendance_saved')) {
                $table->dropColumn('attendance_saved');
            }
        });
    }
};
