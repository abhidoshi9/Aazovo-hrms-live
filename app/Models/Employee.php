<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Employee extends Model
{
    protected $fillable = [
        'emp_code',
        'external_source',
        'external_id',
        'external_role_id',
        'external_role_name',
        'external_status',
        'user_id',
        'name',
        'phone',
        'mobile_number_code',
        'mobile_number',
        'avatar',
        'profile_color',
        'designation',
        'department',
        'job_status',
        'employee_type',
        'experience',
        'location',
        'permanent_address',
        'local_address',
        'country',
        'state',
        'city',
        'firm_id',
        'salary',
        'salary_structure_id',
        'salary_structure_disabled',
        'custom_salary_structure',
        'joining_date',
        'date_of_birth',
        'age',
        'gender',
        'marital_status',
        'blood_group',
        'nationality',
        'emergency_contact_code',
        'emergency_contact',
        'company_numbers',
        'manager',
        'reporting_hr_id',
        'reporting_head_ids',
        'zone_ids',
        'is_zone_head',
        'geo_enabled',
        'policy_id',
        'shift_id',
        'punch_in',
        'punch_out',
        'source',
        'geo_status',
        'monthly_sample',
        'onboarding_checklist',
        'exit_clearance',
        'bank_details',
        'assigned_assets',
        'user_documents',
        'external_metadata',
        'last_synced_at',
    ];

    protected function casts(): array
    {
        return [
            'salary' => 'float',
            'salary_structure_disabled' => 'boolean',
            'custom_salary_structure' => 'array',
            'geo_enabled' => 'boolean',
            'is_zone_head' => 'boolean',
            'monthly_sample' => 'array',
            'company_numbers' => 'array',
            'reporting_head_ids' => 'array',
            'zone_ids' => 'array',
            'onboarding_checklist' => 'array',
            'exit_clearance' => 'array',
            'bank_details' => 'array',
            'assigned_assets' => 'array',
            'user_documents' => 'array',
            'external_metadata' => 'array',
            'joining_date' => 'date',
            'date_of_birth' => 'date',
            'last_synced_at' => 'datetime',
            'age' => 'integer',
            'external_id' => 'integer',
            'external_role_id' => 'integer',
            'reporting_hr_id' => 'integer',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Scope operational queries to active employees (or standalone employees without a user row).
     */
    public function scopeActive($query)
    {
        return $query->where(function ($q) {
            $q->whereDoesntHave('user')
                ->orWhereHas('user', fn ($uq) => $uq->where('is_active', true));
        });
    }

    /**
     * Scope attendance, punch, availability, and device mapping queries to active
     * non-Super Admin employees (Super Admins are exempt from attendance tracking).
     */
    public function scopeAttendanceEligible($query)
    {
        return $query->where(function ($q) {
            $q->whereDoesntHave('user')
                ->orWhereHas('user', function ($uq) {
                    $uq->where('is_active', true)
                        ->where('role', '!=', 'super_admin');
                });
        });
    }

    public function isAttendanceExempt(): bool
    {
        $this->loadMissing('user');
        return (bool) ($this->user && $this->user->isSuperAdmin());
    }

    public function firm()
    {
        return $this->belongsTo(Firm::class);
    }

    public function salaryStructure()
    {
        return $this->belongsTo(SalaryStructure::class);
    }

    public function policy()
    {
        return $this->belongsTo(Policy::class);
    }

    public function shift()
    {
        return $this->belongsTo(Shift::class);
    }

    public function attendanceRecords()
    {
        return $this->hasMany(AttendanceRecord::class);
    }

    public function attendancePunches()
    {
        return $this->hasMany(AttendancePunch::class);
    }

    public function leaveRequests()
    {
        return $this->hasMany(LeaveRequest::class);
    }

    public function attendanceRegularizations()
    {
        return $this->hasMany(AttendanceRegularization::class);
    }

    public function payrollItems()
    {
        return $this->hasMany(PayrollItem::class);
    }

    public function generatedDocuments()
    {
        return $this->hasMany(GeneratedDocument::class);
    }

    public function deviceMappings()
    {
        return $this->hasMany(EmployeeDeviceMapping::class);
    }
}
