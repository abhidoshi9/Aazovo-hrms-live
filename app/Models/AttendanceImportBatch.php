<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AttendanceImportBatch extends Model
{
    protected $fillable = [
        'batch_code',
        'source_channel',
        'device_code',
        'file_name',
        'file_hash',
        'duplicate_strategy',
        'status',
        'total_rows',
        'valid_rows',
        'imported_rows',
        'skipped_duplicates',
        'unmatched_rows',
        'invalid_rows',
        'preview_payload',
        'error_summary',
        'uploaded_by',
        'committed_at',
    ];

    protected function casts(): array
    {
        return [
            'preview_payload' => 'array',
            'error_summary' => 'array',
            'committed_at' => 'datetime',
            'total_rows' => 'integer',
            'valid_rows' => 'integer',
            'imported_rows' => 'integer',
            'skipped_duplicates' => 'integer',
            'unmatched_rows' => 'integer',
            'invalid_rows' => 'integer',
        ];
    }

    public function uploader()
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function punches()
    {
        return $this->hasMany(AttendancePunch::class, 'import_batch_id');
    }
}
