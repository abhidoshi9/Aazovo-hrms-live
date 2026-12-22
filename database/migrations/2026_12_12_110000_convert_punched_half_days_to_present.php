<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('attendance_records')) {
            return;
        }

        // Convert historical punched working-day records previously marked as Half day or Absent
        // to Present so attendance views and payroll no longer apply double half-day deductions.
        DB::table('attendance_records')
            ->whereNotNull('punch_in')
            ->whereNotNull('punch_out')
            ->where('punch_in', '!=', '')
            ->where('punch_out', '!=', '')
            ->where(function ($q) {
                $q->where('is_on_leave', false)->orWhereNull('is_on_leave');
            })
            ->where(function ($q) {
                $q->where('is_msp', false)->orWhereNull('is_msp');
            })
            ->where(function ($q) {
                $q->where('is_half_day', true)
                    ->orWhere('is_absent', true)
                    ->orWhereIn('status', ['Half day', 'Absent']);
            })
            ->update([
                'status' => 'Present',
                'code' => 'P',
                'pill_class' => 'pill-present',
                'is_present' => true,
                'is_half_day' => false,
                'is_absent' => false,
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        // Additive data-normalization migration; do not restore old Half day penalties on rollback.
    }
};
