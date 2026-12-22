<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('app_settings')) {
            return;
        }

        $now = now();
        $existing = DB::table('app_settings')->where('key', 'geo_action_outside')->first();

        if ($existing) {
            if ($existing->value === 'flag') {
                DB::table('app_settings')
                    ->where('key', 'geo_action_outside')
                    ->update(['value' => 'block', 'updated_at' => $now]);
            }
        } else {
            DB::table('app_settings')->insert([
                'key' => 'geo_action_outside',
                'value' => 'block',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        // Additive safety default; do not weaken geofence enforcement on rollback.
    }
};
