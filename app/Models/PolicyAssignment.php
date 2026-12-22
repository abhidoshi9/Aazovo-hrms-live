<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PolicyAssignment extends Model
{
    protected $fillable = [
        'policy_id',
        'policy_version_id',
        'employee_id',
        'effective_from',
        'assigned_by',
    ];

    protected function casts(): array
    {
        return [
            'effective_from' => 'date:Y-m-d',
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

    public function assignedByUser()
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }
}
