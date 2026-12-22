<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LeaveRequest extends Model
{
    protected $fillable = [
        'code',
        'employee_id',
        'from_date',
        'to_date',
        'half_day',
        'half_day_type',
        'is_paid',
        'paid_leave_reason',
        'reason',
        'attachment_path',
        'status',
        'notified',
        'reviewed_by',
        'reviewed_at',
        'remarks',
    ];

    protected function casts(): array
    {
        return [
            'from_date' => 'date:Y-m-d',
            'to_date' => 'date:Y-m-d',
            'half_day' => 'boolean',
            'is_paid' => 'boolean',
            'notified' => 'boolean',
            'reviewed_at' => 'datetime',
        ];
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
