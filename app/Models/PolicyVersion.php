<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PolicyVersion extends Model
{
    protected $fillable = [
        'policy_id',
        'version_number',
        'name',
        'shift_id',
        'late_grace',
        'early_grace',
        'half_day_hours',
        'full_day_hours',
        'ot_grace',
        'min_ot_mins',
        'applicability',
        'effective_from',
        'employee_ids',
        'snapshot',
        'changed_by',
        'change_note',
    ];

    protected function casts(): array
    {
        return [
            'version_number' => 'integer',
            'late_grace' => 'integer',
            'early_grace' => 'integer',
            'half_day_hours' => 'float',
            'full_day_hours' => 'float',
            'ot_grace' => 'integer',
            'min_ot_mins' => 'integer',
            'effective_from' => 'date:Y-m-d',
            'employee_ids' => 'array',
            'snapshot' => 'array',
        ];
    }

    public function policy()
    {
        return $this->belongsTo(Policy::class);
    }

    public function shift()
    {
        return $this->belongsTo(Shift::class);
    }

    public function changedByUser()
    {
        return $this->belongsTo(User::class, 'changed_by');
    }

    public function assignments()
    {
        return $this->hasMany(PolicyAssignment::class);
    }
}
