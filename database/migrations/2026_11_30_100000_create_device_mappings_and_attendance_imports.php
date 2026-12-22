<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_device_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->string('device_code', 100)->default('DEFAULT');
            $table->string('device_name', 120)->nullable();
            $table->string('device_employee_id', 100);
            $table->string('source_type', 50)->default('zkteco_excel');
            $table->boolean('is_active')->default(true);
            $table->string('notes', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['device_code', 'device_employee_id'], 'emp_dev_map_device_emp_unique');
            $table->unique(['employee_id', 'device_code'], 'emp_dev_map_crm_emp_device_unique');
            $table->index(['device_code', 'is_active']);
        });

        Schema::create('attendance_import_batches', function (Blueprint $table) {
            $table->id();
            $table->string('batch_code', 40)->unique();
            $table->string('source_channel', 40)->default('excel_upload');
            $table->string('device_code', 100)->default('DEFAULT');
            $table->string('file_name');
            $table->string('file_hash', 64)->nullable()->index();
            $table->string('duplicate_strategy', 30)->default('skip');
            $table->string('status', 30)->default('previewed');
            $table->integer('total_rows')->default(0);
            $table->integer('valid_rows')->default(0);
            $table->integer('imported_rows')->default(0);
            $table->integer('skipped_duplicates')->default(0);
            $table->integer('unmatched_rows')->default(0);
            $table->integer('invalid_rows')->default(0);
            $table->json('preview_payload')->nullable();
            $table->json('error_summary')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('committed_at')->nullable();
            $table->timestamps();
        });

        Schema::table('attendance_punches', function (Blueprint $table) {
            $table->string('device_code', 100)->nullable()->after('source');
            $table->string('device_employee_id', 100)->nullable()->after('device_code');
            $table->foreignId('import_batch_id')->nullable()->after('device_employee_id')->constrained('attendance_import_batches')->nullOnDelete();
            $table->string('external_punch_key', 120)->nullable()->unique()->after('import_batch_id');
        });
    }

    public function down(): void
    {
        Schema::table('attendance_punches', function (Blueprint $table) {
            $table->dropConstrainedForeignId('import_batch_id');
            $table->dropUnique(['external_punch_key']);
            $table->dropColumn(['device_code', 'device_employee_id', 'external_punch_key']);
        });

        Schema::dropIfExists('attendance_import_batches');
        Schema::dropIfExists('employee_device_mappings');
    }
};
