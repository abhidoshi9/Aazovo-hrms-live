<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GeoFence extends Model
{
    protected $fillable = [
        'code',
        'name',
        'location',
        'latitude',
        'longitude',
        'radius',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
            'radius' => 'integer',
            'is_active' => 'boolean',
        ];
    }
}
