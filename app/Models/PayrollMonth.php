<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PayrollMonth extends Model
{
    protected $fillable = [
        'month',
        'attendance_saved',
        'attendance_submitted',
        'payroll_run',
        'finalized',
        'locked',
        'attendance_submitted_at',
        'payroll_run_at',
        'finalized_at',
        'submitted_firm_ids',
        'submitted_employee_ids',
        'attendance_preview_rows',
    ];

    protected function casts(): array
    {
        return [
            'attendance_saved' => 'boolean',
            'attendance_submitted' => 'boolean',
            'payroll_run' => 'boolean',
            'finalized' => 'boolean',
            'locked' => 'boolean',
            'attendance_submitted_at' => 'datetime',
            'payroll_run_at' => 'datetime',
            'finalized_at' => 'datetime',
            'submitted_firm_ids' => 'array',
            'submitted_employee_ids' => 'array',
            'attendance_preview_rows' => 'array',
        ];
    }

    public function items()
    {
        return $this->hasMany(PayrollItem::class);
    }
}
