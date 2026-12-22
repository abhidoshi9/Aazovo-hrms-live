<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Policy extends Model
{
    protected $fillable = [
        'code',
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
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'late_grace' => 'integer',
            'early_grace' => 'integer',
            'half_day_hours' => 'float',
            'full_day_hours' => 'float',
            'ot_grace' => 'integer',
            'min_ot_mins' => 'integer',
            'effective_from' => 'date:Y-m-d',
        ];
    }

    public function shift()
    {
        return $this->belongsTo(Shift::class);
    }

    public function employees()
    {
        return $this->hasMany(Employee::class);
    }

    public function versions()
    {
        return $this->hasMany(PolicyVersion::class)->orderByDesc('version_number');
    }

    public function assignments()
    {
        return $this->hasMany(PolicyAssignment::class);
    }

    public function createdByUser()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedByUser()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
