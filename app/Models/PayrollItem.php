<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PayrollItem extends Model
{
    protected $fillable = [
        'payroll_month_id',
        'employee_id',
        'base_salary',
        'total_days',
        'working_days',
        'days_worked',
        'holidays_count',
        'weekly_off_count',
        'lwp_days',
        'absent_days',
        'half_days',
        'late_mins',
        'late_deduction',
        'early_mins',
        'early_deduction',
        'ot_mins',
        'ot_pay',
        'gross_earnings',
        'other_deductions',
        'total_deductions',
        'net_payable',
        'component_values',
    ];

    protected function casts(): array
    {
        return [
            'base_salary' => 'float',
            'days_worked' => 'float',
            'lwp_days' => 'float',
            'absent_days' => 'float',
            'late_deduction' => 'float',
            'early_deduction' => 'float',
            'ot_pay' => 'float',
            'gross_earnings' => 'float',
            'other_deductions' => 'float',
            'total_deductions' => 'float',
            'net_payable' => 'float',
            'component_values' => 'array',
        ];
    }

    public function payrollMonth()
    {
        return $this->belongsTo(PayrollMonth::class);
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }
}
