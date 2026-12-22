<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            if (!Schema::hasColumn('employees', 'salary_structure_disabled')) {
                $table->boolean('salary_structure_disabled')->default(false)->after('salary_structure_id');
            }
            if (!Schema::hasColumn('employees', 'custom_salary_structure')) {
                $table->json('custom_salary_structure')->nullable()->after('salary_structure_disabled');
            }
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            if (Schema::hasColumn('employees', 'custom_salary_structure')) {
                $table->dropColumn('custom_salary_structure');
            }
            if (Schema::hasColumn('employees', 'salary_structure_disabled')) {
                $table->dropColumn('salary_structure_disabled');
            }
        });
    }
};
