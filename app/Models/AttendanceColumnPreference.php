<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AttendanceColumnPreference extends Model
{
    protected $fillable = ['user_id', 'columns_config'];

    protected function casts(): array
    {
        return [
            'columns_config' => 'array',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
