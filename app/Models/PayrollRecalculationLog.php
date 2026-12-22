<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PayrollRecalculationLog extends Model
{
    protected $fillable = [
        'month',
        'policy_id',
        'policy_version_id',
        'employee_id',
        'status',
        'is_paid_snapshot',
        'previous_net_payable',
        'new_net_payable',
        'delta_amount',
        'old_snapshot',
        'new_snapshot',
        'adhoc_adjustment_id',
        'arrears_month',
        'recalculated_by',
        'recalculated_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'is_paid_snapshot' => 'boolean',
            'previous_net_payable' => 'float',
            'new_net_payable' => 'float',
            'delta_amount' => 'float',
            'old_snapshot' => 'array',
            'new_snapshot' => 'array',
            'recalculated_at' => 'datetime',
        ];
    }

    public function policy()
    {
        return $this->belongsTo(Policy::class);
    }

    public function policyVersion()
    {
        return $this->belongsTo(PolicyVersion::class);
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function adhocAdjustment()
    {
        return $this->belongsTo(PayrollAdhocAdjustment::class);
    }

    public function recalculatedByUser()
    {
        return $this->belongsTo(User::class, 'recalculated_by');
    }
}
