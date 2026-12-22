<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('attendance_regularizations')) {
            Schema::table('attendance_regularizations', function (Blueprint $table) {
                if (!Schema::hasColumn('attendance_regularizations', 'type')) {
                    $table->string('type', 40)->default('regularization')->after('employee_id');
                }
                if (!Schema::hasColumn('attendance_regularizations', 'approved_time')) {
                    $table->string('approved_time', 10)->nullable()->after('req_out');
                }
            });
        }

        if (Schema::hasTable('attendance_records')) {
            Schema::table('attendance_records', function (Blueprint $table) {
                if (!Schema::hasColumn('attendance_records', 'approved_early')) {
                    $table->boolean('approved_early')->default(false)->after('early_mins');
                }
                if (!Schema::hasColumn('attendance_records', 'approved_late')) {
                    $table->boolean('approved_late')->default(false)->after('late_mins');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('attendance_regularizations')) {
            Schema::table('attendance_regularizations', function (Blueprint $table) {
                if (Schema::hasColumn('attendance_regularizations', 'type')) {
                    $table->dropColumn('type');
                }
                if (Schema::hasColumn('attendance_regularizations', 'approved_time')) {
                    $table->dropColumn('approved_time');
                }
            });
        }

        if (Schema::hasTable('attendance_records')) {
            Schema::table('attendance_records', function (Blueprint $table) {
                if (Schema::hasColumn('attendance_records', 'approved_early')) {
                    $table->dropColumn('approved_early');
                }
                if (Schema::hasColumn('attendance_records', 'approved_late')) {
                    $table->dropColumn('approved_late');
                }
            });
        }
    }
};
