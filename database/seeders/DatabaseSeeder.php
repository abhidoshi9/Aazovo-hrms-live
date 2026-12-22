<?php

namespace Database\Seeders;

use App\Models\AppSetting;
use App\Models\AttendanceColumnPreference;
use App\Models\DocumentTemplate;
use App\Models\Firm;
use App\Models\GeoFence;
use App\Models\Holiday;
use App\Models\Policy;
use App\Models\SalaryComponent;
use App\Models\SalaryStructure;
use App\Models\Shift;
use App\Models\User;
use App\Models\WeeklyOff;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Default Super Admin account (non-destructive if already present)
        $admin = User::firstOrCreate(
            ['email' => 'admin@aazovo.com'],
            [
                'name' => 'System Admin',
                'password' => Hash::make('password123'),
                'role' => 'super_admin',
                'is_active' => true,
            ]
        );

        // 2. Firms
        Firm::firstOrCreate(['name' => 'Aazovo Trade Innovation'], ['code' => 'ATI', 'location' => 'Ahmedabad']);
        Firm::firstOrCreate(['name' => 'OM Communication'], ['code' => 'OMC', 'location' => 'Ahmedabad']);

        // 3. Shifts
        $genShift = Shift::firstOrCreate(['code' => 'shift-gen'], ['name' => 'General shift', 'start_time' => '10:00', 'end_time' => '19:30']);
        Shift::firstOrCreate(['code' => 'shift-early'], ['name' => 'Early shift', 'start_time' => '08:00', 'end_time' => '17:00']);
        $supportShift = Shift::firstOrCreate(['code' => 'shift-support'], ['name' => 'Support shift', 'start_time' => '10:00', 'end_time' => '19:00']);

        // 4. Policies
        Policy::firstOrCreate(
            ['code' => 'pol-office'],
            [
                'name' => 'Office policy',
                'shift_id' => $genShift->id,
                'late_grace' => 15,
                'early_grace' => 0,
                'half_day_hours' => 4,
                'full_day_hours' => 8,
                'ot_grace' => 30,
                'min_ot_mins' => 0,
            ]
        );
        Policy::firstOrCreate(
            ['code' => 'pol-support'],
            [
                'name' => 'Support policy',
                'shift_id' => $supportShift->id,
                'late_grace' => 15,
                'early_grace' => 10,
                'half_day_hours' => 4,
                'full_day_hours' => 8,
                'ot_grace' => 15,
                'min_ot_mins' => 30,
            ]
        );

        // 5. Weekly Offs (preserve existing configuration)
        for ($i = 0; $i <= 6; $i++) {
            WeeklyOff::firstOrCreate(
                ['day_of_week' => $i],
                ['is_active' => ($i === 0)] // 0: Sunday default
            );
        }

        // 6. Holidays
        $holidaysData = [
            ['code' => 'HOL-1', 'date' => '2026-01-14', 'name' => 'Uttarayan', 'applies_to' => 'all'],
            ['code' => 'HOL-2', 'date' => '2026-01-26', 'name' => 'Republic Day', 'applies_to' => 'all'],
            ['code' => 'HOL-3', 'date' => '2026-03-04', 'name' => 'Holi', 'applies_to' => 'all'],
            ['code' => 'HOL-4', 'date' => '2026-08-15', 'name' => 'Independence Day', 'applies_to' => 'all'],
            ['code' => 'HOL-5', 'date' => '2026-10-02', 'name' => 'Gandhi Jayanti', 'applies_to' => 'all'],
            ['code' => 'HOL-6', 'date' => '2026-11-08', 'name' => 'Diwali', 'applies_to' => 'all'],
            ['code' => 'HOL-7', 'date' => '2026-11-10', 'name' => 'Gujarati New Year', 'applies_to' => 'Aazovo Trade Innovation'],
            ['code' => 'HOL-8', 'date' => '2026-12-25', 'name' => 'Christmas', 'applies_to' => 'OM Communication'],
        ];
        foreach ($holidaysData as $h) {
            Holiday::firstOrCreate(['code' => $h['code']], $h);
        }

        // 7. Geo Fences
        $geoData = [
            ['code' => 'GEO-1', 'name' => 'Ahmedabad office', 'location' => 'Ahmedabad', 'latitude' => 23.0225, 'longitude' => 72.5714, 'radius' => 150],
            ['code' => 'GEO-2', 'name' => 'Gandhinagar office', 'location' => 'Gandhinagar', 'latitude' => 23.2156, 'longitude' => 72.6369, 'radius' => 200],
            ['code' => 'GEO-3', 'name' => 'Surat office', 'location' => 'Surat', 'latitude' => 21.1702, 'longitude' => 72.8311, 'radius' => 150],
        ];
        foreach ($geoData as $g) {
            GeoFence::firstOrCreate(['code' => $g['code']], $g);
        }

        // 8. App Settings (only initialize missing keys)
        AppSetting::firstOrCreate(['key' => 'geo_action_outside'], ['value' => 'block']);
        AppSetting::firstOrCreate(['key' => 'working_date'], ['value' => now()->format('Y-m-d')]);

        // 9. Salary Components & Default Structures
        $components = [
            ['name' => 'Basic', 'type' => 'earning', 'formula' => 'BASE*0.5', 'applies_to' => 'all', 'order_index' => 1],
            ['name' => 'HRA', 'type' => 'earning', 'formula' => 'BASIC*0.4', 'applies_to' => 'all', 'order_index' => 2],
            ['name' => 'Special allowance', 'type' => 'earning', 'formula' => 'BASE-BASIC-HRA', 'applies_to' => 'all', 'order_index' => 3],
            ['name' => 'Overtime pay', 'type' => 'earning', 'formula' => 'OT_MINS*(BASIC/TOTAL_DAYS/SHIFT_MINS)', 'applies_to' => 'all', 'order_index' => 4],
            ['name' => 'Late deduction', 'type' => 'deduction', 'formula' => 'LATE_MINS*(GROSS/TOTAL_DAYS/SHIFT_MINS)', 'applies_to' => 'all', 'order_index' => 5],
            ['name' => 'Early going deduction', 'type' => 'deduction', 'formula' => 'EARLY_MINS*(GROSS/TOTAL_DAYS/SHIFT_MINS)', 'applies_to' => 'all', 'order_index' => 6],
            ['name' => 'Unpaid leave and absence', 'type' => 'deduction', 'formula' => '(LWP_DAYS+ABSENT_DAYS)*(GROSS/TOTAL_DAYS)', 'applies_to' => 'all', 'order_index' => 7],
            ['name' => 'Professional tax', 'type' => 'deduction', 'formula' => '200', 'applies_to' => 'all', 'order_index' => 8],
        ];
        foreach ($components as $c) {
            SalaryComponent::firstOrCreate(['name' => $c['name']], $c);
        }
        SalaryStructure::ensureDefaults();

        // 10. Document Templates (non-destructive)
        DocumentTemplate::firstOrCreate(
            ['code' => 'tpl-salary-slip'],
            [
                'name' => 'Standard Salary Slip',
                'type' => 'salary_slip',
                'applies_to' => 'all',
                'body' => "<h3>SALARY SLIP — {{month}}</h3>\n<p><strong>Employee:</strong> {{employee_name}} ({{employee_id}})</p>\n<p><strong>Designation:</strong> {{designation}} | <strong>Department:</strong> {{department}}</p>\n<p><strong>Company:</strong> {{firm}}</p>\n<hr style=\"margin: 12px 0; border: none; border-top: 1px solid #cbd5e1;\"/>\n<p><strong>Monthly Gross Salary:</strong> ₹{{gross}}</p>\n<p><strong>Net Payable Amount:</strong> ₹{{net_payable}}</p>\n<p style=\"margin-top: 16px; font-size: 11px; color: #64748b;\"><em>This is a computer-generated salary slip from Aazovo HRMS Back Office Management System.</em></p>",
            ]
        );
        DocumentTemplate::firstOrCreate(
            ['code' => 'tpl-salary-corporate'],
            [
                'name' => 'Corporate Classic Salary Slip',
                'type' => 'salary_slip',
                'applies_to' => 'all',
                'body' => '<div style="font-family: -apple-system, BlinkMacSystemFont, \'Segoe UI\', Roboto, Helvetica, Arial, sans-serif; color: #1e293b; line-height: 1.5; max-width: 800px; margin: 0 auto; padding: 20px; border: 1px solid #cbd5e1; border-radius: 8px;">
    <div style="display: flex; justify-content: space-between; align-items: flex-start; border-bottom: 2px solid #2563eb; padding-bottom: 12px; margin-bottom: 16px;">
        <div>
            <h2 style="margin: 0; font-size: 20px; font-weight: 700; color: #0f172a; text-transform: uppercase; letter-spacing: 0.5px;">{{firm}}</h2>
            <p style="margin: 3px 0 0; font-size: 12px; color: #64748b;">{{firm_location}} | Official HR & Payroll Record</p>
        </div>
        <div style="text-align: right;">
            <span style="display: inline-block; background: #eff6ff; color: #2563eb; font-weight: 700; font-size: 12px; padding: 4px 10px; border-radius: 4px; border: 1px solid #bfdbfe;">PAYSLIP — {{month}}</span>
            <p style="margin: 4px 0 0; font-size: 11px; color: #64748b;">Date: {{today}}</p>
        </div>
    </div>
    <table style="width: 100%; border-collapse: collapse; margin-bottom: 16px; font-size: 12px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 6px;">
        <tr>
            <td style="padding: 6px 12px; width: 18%; color: #64748b; font-weight: 600;">Employee Name:</td>
            <td style="padding: 6px 12px; width: 32%; font-weight: 700; color: #0f172a;">{{employee_name}}</td>
            <td style="padding: 6px 12px; width: 18%; color: #64748b; font-weight: 600;">Employee ID:</td>
            <td style="padding: 6px 12px; width: 32%; font-weight: 700; color: #2563eb;">{{employee_id}}</td>
        </tr>
        <tr>
            <td style="padding: 6px 12px; color: #64748b; font-weight: 600;">Designation:</td>
            <td style="padding: 6px 12px;">{{designation}}</td>
            <td style="padding: 6px 12px; color: #64748b; font-weight: 600;">Department:</td>
            <td style="padding: 6px 12px;">{{department}}</td>
        </tr>
        <tr>
            <td style="padding: 6px 12px; color: #64748b; font-weight: 600;">Bank & A/C No:</td>
            <td style="padding: 6px 12px;">{{bank_name}} ({{bank_account}})</td>
            <td style="padding: 6px 12px; color: #64748b; font-weight: 600;">PAN / UAN:</td>
            <td style="padding: 6px 12px;">{{pan_number}} / {{uan_number}}</td>
        </tr>
        <tr>
            <td style="padding: 6px 12px; color: #64748b; font-weight: 600;">Date of Joining:</td>
            <td style="padding: 6px 12px;">{{joining_date}}</td>
            <td style="padding: 6px 12px; color: #64748b; font-weight: 600;">Location:</td>
            <td style="padding: 6px 12px;">{{location}}</td>
        </tr>
    </table>
    {{attendance_summary}}
    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin-bottom: 16px;">
        <div>{{earnings_table}}</div>
        <div>{{deductions_table}}</div>
    </div>
    <div style="background: linear-gradient(135deg, #f0fdf4 0%, #dcfce7 100%); border: 1px solid #86efac; border-radius: 6px; padding: 12px 16px; display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
        <div>
            <div style="font-size: 11px; text-transform: uppercase; color: #166534; font-weight: 700; letter-spacing: 0.5px;">Net Salary Payable</div>
            <div style="font-size: 12px; color: #15803d; margin-top: 2px;"><em>In words: {{net_payable_words}}</em></div>
        </div>
        <div style="font-size: 24px; font-weight: 800; color: #15803d;">₹{{net_payable}}</div>
    </div>
    <div style="padding-top: 16px; border-top: 1px dashed #cbd5e1; font-size: 11px; color: #64748b; text-align: center;">
        <p style="margin: 0;"><em>This is system generated document does not require signature.</em></p>
    </div>
</div>',
            ]
        );
        DocumentTemplate::firstOrCreate(
            ['code' => 'tpl-salary-executive'],
            [
                'name' => 'Modern Executive Salary Slip',
                'type' => 'salary_slip',
                'applies_to' => 'all',
                'body' => '<div style="font-family: -apple-system, BlinkMacSystemFont, \'Segoe UI\', Roboto, sans-serif; color: #0f172a; max-width: 800px; margin: 0 auto; padding: 24px; background: #ffffff; border-radius: 12px; border: 1px solid #e2e8f0; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05);">
    <div style="background: #1e293b; color: #ffffff; padding: 18px 20px; border-radius: 8px; display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
        <div>
            <h1 style="margin: 0; font-size: 20px; font-weight: 700; letter-spacing: -0.5px;">{{firm}}</h1>
            <p style="margin: 3px 0 0; font-size: 12px; color: #94a3b8;">Salary Compensation Statement • {{month}}</p>
        </div>
        <div style="text-align: right;">
            <div style="font-size: 11px; color: #cbd5e1; text-transform: uppercase;">Employee Code</div>
            <div style="font-size: 15px; font-weight: 700; color: #38bdf8;">{{employee_id}}</div>
        </div>
    </div>
    <div style="display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; margin-bottom: 20px;">
        <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 12px; text-align: center;">
            <span style="font-size: 11px; color: #64748b; font-weight: 600; text-transform: uppercase;">Gross Earnings</span>
            <div style="font-size: 20px; font-weight: 800; color: #1e293b; margin-top: 4px;">₹{{gross}}</div>
        </div>
        <div style="background: #fef2f2; border: 1px solid #fecaca; border-radius: 8px; padding: 12px; text-align: center;">
            <span style="font-size: 11px; color: #991b1b; font-weight: 600; text-transform: uppercase;">Total Deductions</span>
            <div style="font-size: 20px; font-weight: 800; color: #dc2626; margin-top: 4px;">₹{{total_deductions}}</div>
        </div>
        <div style="background: #ecfdf5; border: 1px solid #a7f3d0; border-radius: 8px; padding: 12px; text-align: center;">
            <span style="font-size: 11px; color: #065f46; font-weight: 600; text-transform: uppercase;">Net Take-Home Pay</span>
            <div style="font-size: 22px; font-weight: 900; color: #059669; margin-top: 4px;">₹{{net_payable}}</div>
        </div>
    </div>
    <div style="display: grid; grid-template-columns: repeat(4, 1fr); gap: 12px; background: #f1f5f9; border-radius: 8px; padding: 12px 16px; margin-bottom: 20px; font-size: 12px;">
        <div><span style="color: #64748b; display: block;">Employee:</span><strong>{{employee_name}}</strong></div>
        <div><span style="color: #64748b; display: block;">Designation:</span><strong>{{designation}}</strong></div>
        <div><span style="color: #64748b; display: block;">Department:</span><strong>{{department}}</strong></div>
        <div><span style="color: #64748b; display: block;">Bank Account:</span><strong>{{bank_account}}</strong></div>
    </div>
    {{attendance_summary}}
    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin-bottom: 20px;">
        <div>{{earnings_table}}</div>
        <div>{{deductions_table}}</div>
    </div>
    <div style="border-top: 1px solid #e2e8f0; padding-top: 14px; display: flex; justify-content: space-between; align-items: center; font-size: 12px;">
        <div style="color: #475569;">Amount in Words: <strong>{{net_payable_words}}</strong></div>
        <div style="background: #e0f2fe; color: #0369a1; padding: 4px 10px; border-radius: 9999px; font-size: 11px; font-weight: 600;">✓ Digitally Verified & Locked</div>
    </div>
</div>',
            ]
        );
        DocumentTemplate::firstOrCreate(
            ['code' => 'tpl-salary-detailed-attendance'],
            [
                'name' => 'Detailed Attendance & OT Salary Slip',
                'type' => 'salary_slip',
                'applies_to' => 'all',
                'body' => '<div style="font-family: -apple-system, BlinkMacSystemFont, \'Segoe UI\', Roboto, sans-serif; color: #1e293b; max-width: 800px; margin: 0 auto; padding: 20px; border: 1px solid #94a3b8; border-radius: 6px;">
    <div style="text-align: center; border-bottom: 2px solid #0f172a; padding-bottom: 10px; margin-bottom: 14px;">
        <h2 style="margin: 0; font-size: 18px; text-transform: uppercase;">{{firm}}</h2>
        <h4 style="margin: 4px 0 0; color: #475569; font-weight: 500; font-size: 13px;">DETAILED ATTENDANCE & PAYROLL DISBURSEMENT REPORT — {{month}}</h4>
    </div>
    <div style="display: flex; justify-content: space-between; font-size: 12px; margin-bottom: 14px; background: #f8fafc; padding: 8px 12px; border: 1px solid #e2e8f0;">
        <span><strong>Emp:</strong> {{employee_name}} ({{employee_id}})</span>
        <span><strong>Dept:</strong> {{department}} ({{designation}})</span>
        <span><strong>Joining:</strong> {{joining_date}}</span>
        <span><strong>Location:</strong> {{location}}</span>
    </div>
    <h5 style="margin: 0 0 6px 0; font-size: 12px; text-transform: uppercase; color: #334155;">Attendance & Timecard Audit</h5>
    <table style="width: 100%; border-collapse: collapse; font-size: 11px; margin-bottom: 14px; text-align: center;">
        <tr style="background: #e2e8f0; font-weight: bold;">
            <td style="padding: 6px; border: 1px solid #cbd5e1;">Total Days</td>
            <td style="padding: 6px; border: 1px solid #cbd5e1;">Working Days</td>
            <td style="padding: 6px; border: 1px solid #cbd5e1;">Days Worked</td>
            <td style="padding: 6px; border: 1px solid #cbd5e1;">LWP Days</td>
            <td style="padding: 6px; border: 1px solid #cbd5e1;">Half Days</td>
            <td style="padding: 6px; border: 1px solid #cbd5e1;">Late Arrival Mins</td>
            <td style="padding: 6px; border: 1px solid #cbd5e1;">Early Going Mins</td>
            <td style="padding: 6px; border: 1px solid #cbd5e1;">Overtime Mins</td>
        </tr>
        <tr>
            <td style="padding: 6px; border: 1px solid #cbd5e1;">{{total_days}}</td>
            <td style="padding: 6px; border: 1px solid #cbd5e1;">{{working_days}}</td>
            <td style="padding: 6px; border: 1px solid #cbd5e1; font-weight: bold; color: #059669;">{{days_worked}}</td>
            <td style="padding: 6px; border: 1px solid #cbd5e1; color: #dc2626;">{{lwp_days}}</td>
            <td style="padding: 6px; border: 1px solid #cbd5e1;">{{half_days}}</td>
            <td style="padding: 6px; border: 1px solid #cbd5e1; color: #d97706;">{{late_mins}}m</td>
            <td style="padding: 6px; border: 1px solid #cbd5e1;">{{early_mins}}m</td>
            <td style="padding: 6px; border: 1px solid #cbd5e1; font-weight: bold; color: #2563eb;">{{ot_mins}}m ({{ot_hours}}h)</td>
        </tr>
    </table>
    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 14px; margin-bottom: 16px;">
        <div>{{earnings_table}}</div>
        <div>{{deductions_table}}</div>
    </div>
    <table style="width: 100%; border-collapse: collapse; font-size: 13px; font-weight: bold; margin-bottom: 16px;">
        <tr style="background: #1e293b; color: #ffffff;">
            <td style="padding: 8px 12px; width: 70%;">NET SALARY PAYABLE: {{net_payable_words}}</td>
            <td style="padding: 8px 12px; width: 30%; text-align: right; font-size: 16px; color: #4ade80;">₹{{net_payable}}</td>
        </tr>
    </table>
    <div style="font-size: 10px; color: #64748b; display: flex; justify-content: space-between;">
        <span>Generated by Aazovo HRMS Attendance & Payroll Synchronization Engine</span>
        <span>Account: {{bank_account}} | IFSC: {{ifsc_code}}</span>
    </div>
</div>',
            ]
        );
        DocumentTemplate::firstOrCreate(
            ['code' => 'tpl-salary-compact'],
            [
                'name' => 'Compact Minimalist Salary Slip',
                'type' => 'salary_slip',
                'applies_to' => 'all',
                'body' => '<div style="font-family: \'Courier New\', Courier, monospace; color: #000000; max-width: 750px; margin: 0 auto; padding: 16px; border: 1px solid #000000;">
    <div style="text-align: center; border-bottom: 1px dashed #000; padding-bottom: 8px; margin-bottom: 10px;">
        <h3 style="margin: 0; font-size: 16px;">{{firm}}</h3>
        <div style="font-size: 11px;">MONTHLY SALARY SLIP — {{month}}</div>
    </div>
    <div style="display: flex; justify-content: space-between; font-size: 11px; margin-bottom: 8px;">
        <div>
            <div>EMP CODE: {{employee_id}}</div>
            <div>NAME: {{employee_name}}</div>
            <div>DESIGNATION: {{designation}}</div>
        </div>
        <div style="text-align: right;">
            <div>DEPARTMENT: {{department}}</div>
            <div>BANK A/C: {{bank_account}}</div>
            <div>DATE: {{today}}</div>
        </div>
    </div>
    <div style="border-top: 1px dashed #000; border-bottom: 1px dashed #000; padding: 6px 0; margin-bottom: 8px; font-size: 10px; display: flex; justify-content: space-between;">
        <span>TOTAL DAYS: {{total_days}}</span>
        <span>WORKED: {{days_worked}}</span>
        <span>LWP: {{lwp_days}}</span>
        <span>LATE: {{late_mins}}m</span>
        <span>OT: {{ot_hours}}h</span>
    </div>
    <div style="display: flex; justify-content: space-between; font-size: 11px; margin-bottom: 8px;">
        <div style="width: 48%;">
            <div style="border-bottom: 1px solid #000; font-weight: bold; margin-bottom: 4px;">EARNINGS (INR)</div>
            <div style="display:flex; justify-content:space-between;"><span>Basic Salary:</span> <span>{{basic}}</span></div>
            <div style="display:flex; justify-content:space-between;"><span>HRA:</span> <span>{{hra}}</span></div>
            <div style="display:flex; justify-content:space-between;"><span>Allowances:</span> <span>{{special_allowance}}</span></div>
            <div style="display:flex; justify-content:space-between;"><span>Overtime Pay:</span> <span>{{ot_pay}}</span></div>
            <div style="border-top: 1px solid #000; font-weight: bold; margin-top: 4px; display:flex; justify-content:space-between;"><span>GROSS:</span> <span>{{gross}}</span></div>
        </div>
        <div style="width: 48%;">
            <div style="border-bottom: 1px solid #000; font-weight: bold; margin-bottom: 4px;">DEDUCTIONS (INR)</div>
            <div style="display:flex; justify-content:space-between;"><span>Late Arrival:</span> <span>{{late_deduction}}</span></div>
            <div style="display:flex; justify-content:space-between;"><span>Early Departure:</span> <span>{{early_deduction}}</span></div>
            <div style="display:flex; justify-content:space-between;"><span>Provident Fund:</span> <span>{{pf}}</span></div>
            <div style="display:flex; justify-content:space-between;"><span>Professional Tax:</span> <span>{{prof_tax}}</span></div>
            <div style="border-top: 1px solid #000; font-weight: bold; margin-top: 4px; display:flex; justify-content:space-between;"><span>DEDUCTIONS:</span> <span>{{total_deductions}}</span></div>
        </div>
    </div>
    <div style="border-top: 1px dashed #000; padding-top: 8px; display: flex; justify-content: space-between; font-size: 13px; font-weight: bold;">
        <span>NET PAYABLE:</span>
        <span>INR {{net_payable}}</span>
    </div>
    <div style="font-size: 10px; margin-top: 4px; text-align: right;">
        ({{net_payable_words}})
    </div>
</div>',
            ]
        );
        DocumentTemplate::firstOrCreate(
            ['code' => 'tpl-offer-letter'],
            [
                'name' => 'Executive Offer Letter',
                'type' => 'offer_letter',
                'applies_to' => 'all',
                'body' => "<h3>OFFER OF EMPLOYMENT</h3>\n<p>Date: {{today}}</p>\n<p>Dear <strong>{{employee_name}}</strong>,</p>\n<p>We are pleased to extend this offer for the position of <strong>{{designation}}</strong> in the <strong>{{department}}</strong> department at <strong>{{firm}}</strong>, Gujarat, India.</p>\n<p>Your joining date is scheduled for <strong>{{joining_date}}</strong>. Your monthly compensation will be <strong>₹{{gross}}</strong>.</p>\n<p>This offer connects directly to your job application and is subject to standard organizational verification.</p>\n<p style=\"margin-top: 24px; font-size: 12px; color: #475569;\"><em>This is system generated document does not require signature.</em></p>",
            ]
        );

        // 11. Default Column Preference for Admin (without seeding fake employees, leaves, ARs, or audit logs)
        // Import live portal employees via: php artisan hrms:import-aazovo-users
        $defaultColumns = [
            'emp' => ['label' => 'ID / Name', 'visible' => true, 'locked' => true],
            'designation' => ['label' => 'Designation', 'visible' => true],
            'department' => ['label' => 'Department', 'visible' => true],
            'location' => ['label' => 'Location', 'visible' => true],
            'firm' => ['label' => 'Firm', 'visible' => true],
            'geoMapping' => ['label' => 'Geo mapping', 'visible' => false],
            'source' => ['label' => 'Source', 'visible' => false],
            'policy' => ['label' => 'Policy', 'visible' => true],
            'shiftTime' => ['label' => 'Shift time', 'visible' => true],
            'inTime' => ['label' => 'In time', 'visible' => true],
            'outTime' => ['label' => 'Out time', 'visible' => true],
            'msp' => ['label' => 'MSP', 'visible' => true],
            'absent' => ['label' => 'Absent', 'visible' => true],
            'present' => ['label' => 'Present', 'visible' => true],
            'halfDay' => ['label' => 'Half day', 'visible' => true],
            'holiday' => ['label' => 'Holiday', 'visible' => true],
        ];

        AttendanceColumnPreference::firstOrCreate(
            ['user_id' => $admin->id],
            ['columns_config' => $defaultColumns]
        );
    }
}
