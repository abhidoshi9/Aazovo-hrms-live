<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PayrollAdhocAdjustment extends Model
{
    protected $fillable = [
        'employee_id',
        'month',
        'type',
        'reason',
        'amount',
        'notes',
        'source',
        'status',
        'authorized_by',
        'authorized_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'float',
            'authorized_at' => 'datetime',
        ];
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function authorizer()
    {
        return $this->belongsTo(User::class, 'authorized_by');
    }
}
