<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_device_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('expo_push_token', 255)->unique();
            $table->string('platform', 30)->default('android');
            $table->string('device_name', 120)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'is_active']);
        });

        Schema::create('user_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('category', 60)->default('general');
            $table->string('title', 180);
            $table->text('message');
            $table->string('target_route', 160)->nullable();
            $table->json('metadata')->nullable();
            $table->boolean('is_read')->default(false);
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'is_read']);
        });

        if (Schema::hasTable('leave_requests') && !Schema::hasColumn('leave_requests', 'attachment_path')) {
            Schema::table('leave_requests', function (Blueprint $table) {
                $table->string('attachment_path', 255)->nullable()->after('remarks');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('leave_requests') && Schema::hasColumn('leave_requests', 'attachment_path')) {
            Schema::table('leave_requests', function (Blueprint $table) {
                $table->dropColumn('attachment_path');
            });
        }

        Schema::dropIfExists('user_notifications');
        Schema::dropIfExists('user_device_tokens');
    }
};
