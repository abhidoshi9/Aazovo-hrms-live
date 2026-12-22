<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AttendancePunch extends Model
{
    protected $fillable = [
        'employee_id',
        'punch_time',
        'type',
        'source',
        'device_code',
        'device_employee_id',
        'import_batch_id',
        'external_punch_key',
        'latitude',
        'longitude',
        'geo_status',
        'ip_address',
    ];

    protected function casts(): array
    {
        return [
            'punch_time' => 'datetime',
            'latitude' => 'float',
            'longitude' => 'float',
        ];
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function importBatch()
    {
        return $this->belongsTo(AttendanceImportBatch::class, 'import_batch_id');
    }
}
