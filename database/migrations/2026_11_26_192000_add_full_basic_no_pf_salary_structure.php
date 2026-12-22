<?php

use App\Models\SalaryStructure;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        SalaryStructure::query()->update(['is_default' => false]);

        $structure = SalaryStructure::updateOrCreate(
            ['code' => 'IND-FULL-BASIC-NO-PF'],
            [
                'name' => 'Full Basic Salary Only (No HRA / Allowances / No PF)',
                'description' => '100% of salary is treated as Basic Salary without HRA or Special/Other Allowances, and without PF/ESIC deductions. Only Overtime Pay and attendance deductions apply.',
                'is_default' => true,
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
            ]
        );

        // Reassign employees who were on the old PF/ESIC statutory default to Full Basic (No PF)
        $oldDefaultIds = DB::table('salary_structures')
            ->whereIn('code', ['IND-STD-PF-ESIC', 'IND-STD-PF', 'IND-METRO-50'])
            ->pluck('id')
            ->all();

        if (!empty($oldDefaultIds)) {
            DB::table('employees')
                ->whereIn('salary_structure_id', $oldDefaultIds)
                ->update(['salary_structure_id' => $structure->id]);
        }
    }

    public function down(): void
    {
        // Intentionally left as a no-op.
    }
};
