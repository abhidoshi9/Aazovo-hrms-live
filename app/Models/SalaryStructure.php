<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SalaryStructure extends Model
{
    protected $fillable = [
        'code',
        'name',
        'description',
        'is_default',
        'is_statutory',
        'rules',
        'components',
    ];

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'is_statutory' => 'boolean',
            'rules' => 'array',
            'components' => 'array',
        ];
    }

    public function employees()
    {
        return $this->hasMany(Employee::class);
    }

    /**
     * Ensure predefined Indian Government statutory salary structures exist without
     * overwriting any existing customized salary structures.
     */
    public static function ensureDefaults(): void
    {
        $hasAnyDefault = static::where('is_default', true)->exists();

        $defaults = [
            [
                'code' => 'IND-FULL-BASIC-NO-PF',
                'name' => 'Full Basic Salary Only (No HRA / Allowances / No PF)',
                'description' => '100% of salary is treated as Basic Salary without HRA or Special/Other Allowances, and without PF/ESIC deductions. Only Overtime Pay and attendance deductions apply.',
                'is_default' => !$hasAnyDefault,
                'is_statutory' => true,
                'rules' => [
                    '100% Full Salary as Basic Pay (No HRA or Special/Other Allowances)',
                    'EPF & ESIC: Not enrolled (₹0 deduction)',
                    'Overtime Pay & Attendance Deductions (Late, Early, LWP) from Payroll',
                ],
                'components' => [
                    ['name' => 'Basic', 'type' => 'earning', 'formula' => 'BASE', 'rule_note' => '100% Full Salary as Basic'],
                    ['name' => 'Overtime pay', 'type' => 'earning', 'formula' => 'OT_MINS*PER_MINUTE_SALARY*OT_MULTIPLIER', 'rule_note' => 'Dynamic OT Multiplier'],
                    ['name' => 'Late deduction', 'type' => 'deduction', 'formula' => 'LATE_MINS*PER_MINUTE_SALARY', 'rule_note' => 'Per-Minute Attendance Rule'],
                    ['name' => 'Early going deduction', 'type' => 'deduction', 'formula' => 'EARLY_MINS*PER_MINUTE_SALARY', 'rule_note' => 'Per-Minute Attendance Rule'],
                    ['name' => 'Unpaid leave and absence', 'type' => 'deduction', 'formula' => '(LWP_DAYS+ABSENT_DAYS)*(BASE/TOTAL_DAYS)', 'rule_note' => 'LWP & Absence Deduction'],
                ],
            ],
            [
                'code' => 'IND-STD-PF-ESIC',
                'name' => 'Indian Standard (EPF 12% + ESIC 0.75% + PT)',
                'description' => 'Aligned with Code on Wages 2019, EPF Act 1952 (12% capped ₹15,000), ESI Act 1948 (0.75% up to ₹21,000 gross), and State PT.',
                'is_default' => false,
                'is_statutory' => true,
                'rules' => [
                    'Code on Wages 2019: Basic Pay ≥ 50% of CTC',
                    'EPF Act 1952: Employee 12% of Basic (capped at ₹15,000 -> ₹1,800 max)',
                    'ESI Act 1948: Employee 0.75% when Gross ≤ ₹21,000',
                    'State Professional Tax (PT): ₹200/month',
                ],
                'components' => [
                    ['name' => 'Basic', 'type' => 'earning', 'formula' => 'BASE*0.5', 'rule_note' => 'Code on Wages: 50% of Gross'],
                    ['name' => 'HRA', 'type' => 'earning', 'formula' => 'BASIC*0.4', 'rule_note' => '40% of Basic (Non-Metro)'],
                    ['name' => 'Special allowance', 'type' => 'earning', 'formula' => 'BASE-BASIC-HRA', 'rule_note' => 'Balancing Allowance'],
                    ['name' => 'Overtime pay', 'type' => 'earning', 'formula' => 'OT_MINS*PER_MINUTE_SALARY*OT_MULTIPLIER', 'rule_note' => 'Dynamic OT Multiplier'],
                    ['name' => 'Employee EPF (12%)', 'type' => 'deduction', 'formula' => 'MIN(BASIC,15000)*0.12', 'rule_note' => 'EPF Act 1952 (₹15,000 Wage Ceiling)'],
                    ['name' => 'Employee ESIC (0.75%)', 'type' => 'deduction', 'formula' => '(BASE<=21000)*(BASE*0.0075)', 'rule_note' => 'ESI Act 1948 (Applicable ≤ ₹21,000)'],
                    ['name' => 'Professional tax', 'type' => 'deduction', 'formula' => '200', 'rule_note' => 'State PT Slab ₹200/mo'],
                    ['name' => 'Late deduction', 'type' => 'deduction', 'formula' => 'LATE_MINS*PER_MINUTE_SALARY', 'rule_note' => 'Per-Minute Attendance Rule'],
                    ['name' => 'Early going deduction', 'type' => 'deduction', 'formula' => 'EARLY_MINS*PER_MINUTE_SALARY', 'rule_note' => 'Per-Minute Attendance Rule'],
                    ['name' => 'Unpaid leave and absence', 'type' => 'deduction', 'formula' => '(LWP_DAYS+ABSENT_DAYS)*(BASE/TOTAL_DAYS)', 'rule_note' => 'LWP & Absence Deduction'],
                ],
            ],
            [
                'code' => 'IND-STD-PF',
                'name' => 'Indian Standard EPF + PT (Salary > ₹21,000)',
                'description' => 'For staff above the ₹21,000 ESIC threshold: 50% Basic, 40% HRA, Special Allowance, EPF (12% capped ₹1,800), and Professional Tax ₹200.',
                'is_default' => false,
                'is_statutory' => true,
                'rules' => [
                    'Code on Wages 2019: Basic Pay = 50% of CTC',
                    'EPF Act 1952: 12% of Basic (capped ₹15,000 -> ₹1,800)',
                    'ESIC Exempt: Gross > ₹21,000 ceiling',
                    'State Professional Tax (PT): ₹200/month',
                ],
                'components' => [
                    ['name' => 'Basic', 'type' => 'earning', 'formula' => 'BASE*0.5', 'rule_note' => '50% of Base Salary'],
                    ['name' => 'HRA', 'type' => 'earning', 'formula' => 'BASIC*0.4', 'rule_note' => '40% of Basic'],
                    ['name' => 'Special allowance', 'type' => 'earning', 'formula' => 'BASE-BASIC-HRA', 'rule_note' => 'Balancing Allowance'],
                    ['name' => 'Overtime pay', 'type' => 'earning', 'formula' => 'OT_MINS*PER_MINUTE_SALARY*OT_MULTIPLIER', 'rule_note' => 'Dynamic OT Multiplier'],
                    ['name' => 'Employee EPF (12%)', 'type' => 'deduction', 'formula' => 'MIN(BASIC,15000)*0.12', 'rule_note' => 'Capped at ₹1,800/mo'],
                    ['name' => 'Professional tax', 'type' => 'deduction', 'formula' => '200', 'rule_note' => 'State PT Slab ₹200/mo'],
                    ['name' => 'Late deduction', 'type' => 'deduction', 'formula' => 'LATE_MINS*PER_MINUTE_SALARY', 'rule_note' => 'Per-Minute Attendance Rule'],
                    ['name' => 'Early going deduction', 'type' => 'deduction', 'formula' => 'EARLY_MINS*PER_MINUTE_SALARY', 'rule_note' => 'Per-Minute Attendance Rule'],
                    ['name' => 'Unpaid leave and absence', 'type' => 'deduction', 'formula' => '(LWP_DAYS+ABSENT_DAYS)*(BASE/TOTAL_DAYS)', 'rule_note' => 'LWP & Absence Deduction'],
                ],
            ],
            [
                'code' => 'IND-METRO-50',
                'name' => 'Indian Metro Structure (Basic 50% + Metro HRA 50% + EPF)',
                'description' => 'Metro city tax-optimized Indian salary structure with 50% Basic, 50% Metro HRA (Sec 10(13A)), EPF, and Professional Tax.',
                'is_default' => false,
                'is_statutory' => true,
                'rules' => [
                    'Code on Wages 2019: Basic Pay = 50% of CTC',
                    'Income Tax Act Sec 10(13A): Metro HRA = 50% of Basic',
                    'EPF Act 1952: 12% of Basic (capped ₹15,000)',
                    'State Professional Tax (PT): ₹200/month',
                ],
                'components' => [
                    ['name' => 'Basic', 'type' => 'earning', 'formula' => 'BASE*0.5', 'rule_note' => '50% of Base Salary'],
                    ['name' => 'HRA', 'type' => 'earning', 'formula' => 'BASIC*0.5', 'rule_note' => '50% of Basic (Metro Sec 10(13A))'],
                    ['name' => 'Special allowance', 'type' => 'earning', 'formula' => 'BASE-BASIC-HRA', 'rule_note' => '25% Balancing Allowance'],
                    ['name' => 'Overtime pay', 'type' => 'earning', 'formula' => 'OT_MINS*PER_MINUTE_SALARY*OT_MULTIPLIER', 'rule_note' => 'Dynamic OT Multiplier'],
                    ['name' => 'Employee EPF (12%)', 'type' => 'deduction', 'formula' => 'MIN(BASIC,15000)*0.12', 'rule_note' => 'Capped at ₹1,800/mo'],
                    ['name' => 'Professional tax', 'type' => 'deduction', 'formula' => '200', 'rule_note' => 'State PT Slab ₹200/mo'],
                    ['name' => 'Late deduction', 'type' => 'deduction', 'formula' => 'LATE_MINS*PER_MINUTE_SALARY', 'rule_note' => 'Per-Minute Attendance Rule'],
                    ['name' => 'Early going deduction', 'type' => 'deduction', 'formula' => 'EARLY_MINS*PER_MINUTE_SALARY', 'rule_note' => 'Per-Minute Attendance Rule'],
                    ['name' => 'Unpaid leave and absence', 'type' => 'deduction', 'formula' => '(LWP_DAYS+ABSENT_DAYS)*(BASE/TOTAL_DAYS)', 'rule_note' => 'LWP & Absence Deduction'],
                ],
            ],
            [
                'code' => 'IND-CONSULTANT-194J',
                'name' => 'Indian Retainer / Consultant (No PF/ESIC, TDS 194J 10%)',
                'description' => 'Contract / professional retainer structure under Income Tax Sec 194J (10% TDS above ₹30,000), without PF or ESIC.',
                'is_default' => false,
                'is_statutory' => true,
                'rules' => [
                    '100% Consolidated Professional Retainer Fee',
                    'EPF & ESIC: Exempt for Independent Consultants',
                    'Income Tax Act Sec 194J: 10% TDS if Base > ₹30,000',
                ],
                'components' => [
                    ['name' => 'Professional Retainer', 'type' => 'earning', 'formula' => 'BASE', 'rule_note' => '100% Consolidated Retainer'],
                    ['name' => 'Overtime pay', 'type' => 'earning', 'formula' => 'OT_MINS*PER_MINUTE_SALARY*OT_MULTIPLIER', 'rule_note' => 'Dynamic OT Multiplier'],
                    ['name' => 'TDS Sec 194J (10%)', 'type' => 'deduction', 'formula' => '(BASE>30000)*(BASE*0.10)', 'rule_note' => '10% TDS above ₹30,000 threshold'],
                    ['name' => 'Late deduction', 'type' => 'deduction', 'formula' => 'LATE_MINS*PER_MINUTE_SALARY', 'rule_note' => 'Per-Minute Attendance Rule'],
                    ['name' => 'Early going deduction', 'type' => 'deduction', 'formula' => 'EARLY_MINS*PER_MINUTE_SALARY', 'rule_note' => 'Per-Minute Attendance Rule'],
                    ['name' => 'Unpaid leave and absence', 'type' => 'deduction', 'formula' => '(LWP_DAYS+ABSENT_DAYS)*(BASE/TOTAL_DAYS)', 'rule_note' => 'Absence Proration'],
                ],
            ],
        ];

        $existingCodes = static::whereIn('code', array_column($defaults, 'code'))
            ->pluck('code')
            ->all();

        foreach ($defaults as $item) {
            if (in_array($item['code'], $existingCodes, true)) {
                continue;
            }
            static::create($item);
        }
    }
}
