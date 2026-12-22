<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AttendanceRecord extends Model
{
    protected $fillable = [
        'employee_id',
        'date',
        'punch_in',
        'punch_out',
        'worked_mins',
        'worked_hours',
        'late_mins',
        'early_mins',
        'ot_mins',
        'approved_early',
        'approved_late',
        'manual_override',
        'status',
        'code',
        'pill_class',
        'source',
        'geo_status',
        'shift_time',
        'is_holiday',
        'is_weekly_off',
        'is_on_leave',
        'is_half_day',
        'is_absent',
        'is_msp',
        'is_present',
        'leave_reason',
        'holiday_name',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date:Y-m-d',
            'worked_mins' => 'integer',
            'worked_hours' => 'float',
            'late_mins' => 'integer',
            'early_mins' => 'integer',
            'ot_mins' => 'integer',
            'is_holiday' => 'boolean',
            'is_weekly_off' => 'boolean',
            'is_on_leave' => 'boolean',
            'is_half_day' => 'boolean',
            'is_absent' => 'boolean',
            'is_msp' => 'boolean',
            'is_present' => 'boolean',
            'approved_early' => 'boolean',
            'approved_late' => 'boolean',
            'manual_override' => 'boolean',
        ];
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }
}
