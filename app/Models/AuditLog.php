<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AuditLog extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'user_id',
        'user_name',
        'action',
        'category',
        'method',
        'details',
        'before_changes',
        'after_changes',
        'ip_address',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'before_changes' => 'array',
            'after_changes' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
