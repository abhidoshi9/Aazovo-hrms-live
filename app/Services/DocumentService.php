<?php

namespace App\Services;

use App\Models\DocumentTemplate;
use App\Models\Employee;
use App\Models\Firm;
use App\Models\GeneratedDocument;
use App\Models\PayrollAdhocAdjustment;
use App\Models\PayrollItem;
use App\Models\PayrollMonth;
use Illuminate\Support\Facades\Schema;
use App\Models\SalaryComponent;
use App\Models\SalaryStructure;
use App\Models\User;
use Carbon\Carbon;

class DocumentService
{
    protected PayrollService $payrollService;

    public function __construct(PayrollService $payrollService)
    {
        $this->payrollService = $payrollService;
    }

    public function renderTemplate(DocumentTemplate $template, Employee $employee, string $month, array $additionalData = []): string
    {
        $employee->loadMissing(['firm', 'salaryStructure']);
        $content = $template->body;

        // Fetch payroll calculation for the month
        $mState = PayrollMonth::where('month', $month)->first();
        $payrollItem = $mState ? PayrollItem::where('payroll_month_id', $mState->id)->where('employee_id', $employee->id)->first() : null;

        $calcRow = null;
        if (!$payrollItem) {
            $master = $this->payrollService->calculateSalaryMaster($month);
            foreach ($master as $m) {
                if ($m['employee']->id === $employee->id) {
                    $calcRow = $m;
                    break;
                }
            }
        }

        $gross = $payrollItem ? (float) $payrollItem->gross_earnings : ($calcRow ? (float) $calcRow['gross_earnings'] : (float) $employee->salary);
        $totalDeductions = $payrollItem ? (float) $payrollItem->total_deductions : ($calcRow ? (float) $calcRow['total_deductions'] : 0.0);
        $netPayable = $payrollItem ? (float) $payrollItem->net_payable : ($calcRow ? (float) $calcRow['net_payable'] : $gross);
        $lateDed = $payrollItem ? (float) $payrollItem->late_deduction : ($calcRow ? (float) $calcRow['late_deduction'] : 0.0);
        $earlyDed = $payrollItem ? (float) $payrollItem->early_deduction : ($calcRow ? (float) $calcRow['early_deduction'] : 0.0);
        $otPay = $payrollItem ? (float) $payrollItem->ot_pay : ($calcRow ? (float) $calcRow['ot_pay'] : 0.0);

        // Attendance stats
        $totalDays = $payrollItem ? $payrollItem->total_days : ($calcRow['attendance']['total_days'] ?? 30);
        $workingDays = $payrollItem ? $payrollItem->working_days : ($calcRow['attendance']['working_days'] ?? 26);
        $daysWorked = $payrollItem ? $payrollItem->days_worked : ($calcRow['attendance']['days_worked'] ?? 25);
        $lwpDays = $payrollItem ? $payrollItem->lwp_days : ($calcRow['attendance']['lwp_days'] ?? 0);
        $halfDays = $payrollItem ? $payrollItem->half_days : ($calcRow['attendance']['half_days'] ?? 0);
        $lateMins = $payrollItem ? $payrollItem->late_mins : ($calcRow['attendance']['late_mins'] ?? 0);
        $earlyMins = $payrollItem ? $payrollItem->early_mins : ($calcRow['attendance']['early_mins'] ?? 0);
        $otMins = $payrollItem ? $payrollItem->ot_mins : ($calcRow['attendance']['ot_mins'] ?? 0);
        $otHours = round($otMins / 60, 1);

        $isCustomAssigned = (!empty($employee->custom_salary_structure['components']) && is_array($employee->custom_salary_structure['components']))
            || ($employee->salaryStructure && !$employee->salaryStructure->is_statutory);

        // Component breakdown strictly from employee's assigned salary structure and payroll.
        // For statutory structures, HRA and Special/Other Allowances are consolidated into Basic Salary.
        $compVals = $payrollItem ? ($payrollItem->component_values ?? []) : ($calcRow['component_values'] ?? []);
        $rawBasic = (float) ($compVals['BASIC'] ?? ($compVals['CONSOLIDATED_BASE'] ?? 0));
        $rawHra = (float) ($compVals['HRA'] ?? 0);
        $rawSpecial = (float) ($compVals['SPECIAL_ALLOWANCE'] ?? ($compVals['SPECIAL'] ?? 0));
        $basic = $isCustomAssigned ? $rawBasic : ($rawBasic + $rawHra + $rawSpecial);
        $hra = $isCustomAssigned ? $rawHra : 0.0;
        $special = $isCustomAssigned ? $rawSpecial : 0.0;
        $pf = (float) ($compVals['EMPLOYEE_EPF_(12%)'] ?? ($compVals['PF'] ?? ($compVals['PROVIDENT_FUND'] ?? 0)));
        $pt = (float) ($compVals['PROFESSIONAL_TAX'] ?? ($compVals['PT'] ?? 0));
        $lwpDed = (float) ($compVals['UNPAID_LEAVE_AND_ABSENCE'] ?? ($compVals['LWP_DEDUCTION'] ?? 0));

        // Statutory dummy details
        $bankName = 'HDFC Bank Ltd.';
        $bankAccount = 'XXXX' . str_pad((string) (1234 + $employee->id * 37), 8, '0', STR_PAD_LEFT);
        $ifsc = 'HDFC0001842';
        $pan = 'AAZ' . strtoupper(substr(md5($employee->name . 'pan'), 0, 5)) . 'P';
        $uan = '101928' . str_pad((string) ($employee->id * 4321), 6, '0', STR_PAD_LEFT);
        $pfNo = 'GJ/AHD/008291/' . $employee->emp_code;

        $resolvedFirm = null;
        if (!empty($additionalData['active_firm']) && $additionalData['active_firm'] !== 'all') {
            $resolvedFirm = Firm::where('name', $additionalData['active_firm'])->first();
        } elseif ($template->applies_to && $template->applies_to !== 'all') {
            $resolvedFirm = Firm::where('name', $template->applies_to)->first();
        }
        if (!$resolvedFirm) {
            $resolvedFirm = $employee->firm;
        }

        $firmName = $resolvedFirm ? $resolvedFirm->name : (!empty($additionalData['active_firm']) ? $additionalData['active_firm'] : 'Aazovo HRMS');
        $firmLocation = $resolvedFirm ? $resolvedFirm->location : 'Ahmedabad, Gujarat';

        $netWords = $this->numberToWords((int) round($netPayable)) . ' Rupees Only';

        $assignedComponents = $this->resolveEmployeeComponents($employee);
        $earningsRows = [];
        $deductionRows = [];
        $renderedKeys = [];

        $labelOverrides = [
            'BASIC' => 'Basic Salary',
            'HRA' => 'House Rent Allowance (HRA)',
            'SPECIAL_ALLOWANCE' => 'Special / Other Allowances',
            'SPECIAL' => 'Special / Other Allowances',
            'OVERTIME_PAY' => "Overtime Pay ({$otHours} hrs)",
            'LATE_DEDUCTION' => "Late Arrival Penalty ({$lateMins}m)",
            'EARLY_GOING_DEDUCTION' => "Early Departure Penalty ({$earlyMins}m)",
            'UNPAID_LEAVE_AND_ABSENCE' => 'Unpaid Leave & Absence (LWP)',
        ];

        foreach ($assignedComponents as $comp) {
            $compName = is_array($comp) ? ($comp['name'] ?? '') : ($comp->name ?? '');
            $compType = is_array($comp) ? ($comp['type'] ?? 'earning') : ($comp->type ?? 'earning');
            if ($compName === '') {
                continue;
            }
            $varName = strtoupper(preg_replace('/\s+/', '_', trim($compName)));
            $renderedKeys[$varName] = true;

            // For statutory structures, do not display HRA or Special/Other Allowances on the salary slip
            if (!$isCustomAssigned && in_array($varName, ['HRA', 'SPECIAL_ALLOWANCE', 'SPECIAL'], true)) {
                continue;
            }

            $amount = array_key_exists($varName, $compVals) ? (float) $compVals[$varName] : 0.0;
            if ($varName === 'BASIC') {
                $amount = $basic;
            } elseif ($varName === 'OVERTIME_PAY' && !array_key_exists($varName, $compVals)) {
                $amount = $otPay;
            } elseif ($varName === 'LATE_DEDUCTION' && !array_key_exists($varName, $compVals)) {
                $amount = $lateDed;
            } elseif ($varName === 'EARLY_GOING_DEDUCTION' && !array_key_exists($varName, $compVals)) {
                $amount = $earlyDed;
            }

            $label = $labelOverrides[$varName] ?? $compName;
            if ($compType === 'earning') {
                $earningsRows[] = ['label' => $label, 'amount' => $amount];
            } else {
                $deductionRows[] = ['label' => $label, 'amount' => $amount];
            }
        }

        // Always include OT and attendance/payroll deductions from payroll even if not listed in structure
        if (!isset($renderedKeys['OVERTIME_PAY']) && $otPay > 0) {
            $earningsRows[] = ['label' => "Overtime Pay ({$otHours} hrs)", 'amount' => $otPay];
            $renderedKeys['OVERTIME_PAY'] = true;
        }
        if (!isset($renderedKeys['LATE_DEDUCTION']) && $lateDed > 0) {
            $deductionRows[] = ['label' => "Late Arrival Penalty ({$lateMins}m)", 'amount' => $lateDed];
            $renderedKeys['LATE_DEDUCTION'] = true;
        }
        if (!isset($renderedKeys['EARLY_GOING_DEDUCTION']) && $earlyDed > 0) {
            $deductionRows[] = ['label' => "Early Departure Penalty ({$earlyMins}m)", 'amount' => $earlyDed];
            $renderedKeys['EARLY_GOING_DEDUCTION'] = true;
        }

        // Reconcile any remaining payroll deduction amount (e.g., extra payroll-saved deductions)
        $adhocItems = is_array($compVals['ADHOC_ITEMS'] ?? null)
            ? $compVals['ADHOC_ITEMS']
            : (Schema::hasTable('payroll_adhoc_adjustments')
                ? PayrollAdhocAdjustment::where('employee_id', $employee->id)
                    ->where('month', $month)
                    ->orderBy('id')
                    ->get()
                    ->map(fn ($a) => ['type' => $a->type, 'reason' => $a->reason, 'amount' => (float) $a->amount])
                    ->all()
                : []);

        foreach ($adhocItems as $item) {
            $itemAmount = (float) ($item['amount'] ?? 0);
            if ($itemAmount <= 0) {
                continue;
            }
            $itemReason = trim((string) ($item['reason'] ?? 'Adhoc Adjustment'));
            if (($item['type'] ?? 'addition') === 'addition') {
                $earningsRows[] = ['label' => "{$itemReason} (Adhoc)", 'amount' => $itemAmount];
            } else {
                $deductionRows[] = ['label' => "{$itemReason} (Adhoc)", 'amount' => $itemAmount];
            }
        }
        $renderedKeys['ADHOC_ADDITIONS'] = true;
        $renderedKeys['ADHOC_DEDUCTIONS'] = true;
        $renderedKeys['ADHOC_ITEMS'] = true;

        $deductionSum = array_sum(array_column($deductionRows, 'amount'));
        if ($totalDeductions > $deductionSum + 0.01) {
            $knownEarningKeys = ['BASIC', 'HRA', 'SPECIAL_ALLOWANCE', 'SPECIAL', 'CONSOLIDATED_BASE', 'RETAINER_/_GROSS_FEE', 'ADHOC_ADDITIONS', 'ADHOC_DEDUCTIONS', 'ADHOC_ITEMS'];
            foreach ($compVals as $key => $val) {
                $numVal = (float) $val;
                if (!isset($renderedKeys[$key]) && !in_array($key, $knownEarningKeys, true) && $numVal > 0 && $deductionSum + $numVal <= $totalDeductions + 0.01) {
                    $deductionRows[] = [
                        'label' => ucwords(strtolower(str_replace('_', ' ', $key))),
                        'amount' => $numVal,
                    ];
                    $deductionSum += $numVal;
                    $renderedKeys[$key] = true;
                }
            }
            $remainingDed = round($totalDeductions - $deductionSum, 2);
            if ($remainingDed > 0.01) {
                $deductionRows[] = ['label' => 'Other Deductions', 'amount' => $remainingDed];
            }
        }

        if (empty($earningsRows)) {
            $earningsRows[] = ['label' => 'Gross Earnings', 'amount' => $gross];
        }

        $earningsBodyHtml = '';
        foreach ($earningsRows as $row) {
            $safeLabel = htmlspecialchars((string) $row['label'], ENT_QUOTES, 'UTF-8');
            $earningsBodyHtml .= "
                <tr>
                    <td style=\"padding:6px 10px; border:1px solid #e2e8f0;\">{$safeLabel}</td>
                    <td style=\"padding:6px 10px; border:1px solid #e2e8f0; text-align:right;\">" . number_format((float) $row['amount'], 2) . "</td>
                </tr>";
        }

        $deductionsBodyHtml = '';
        if (empty($deductionRows)) {
            $deductionsBodyHtml = "
                <tr>
                    <td style=\"padding:6px 10px; border:1px solid #e2e8f0; color:#64748b;\" colspan=\"2\">No Deductions</td>
                </tr>";
        } else {
            foreach ($deductionRows as $row) {
                $safeLabel = htmlspecialchars((string) $row['label'], ENT_QUOTES, 'UTF-8');
                $deductionsBodyHtml .= "
                <tr>
                    <td style=\"padding:6px 10px; border:1px solid #e2e8f0;\">{$safeLabel}</td>
                    <td style=\"padding:6px 10px; border:1px solid #e2e8f0; text-align:right;\">" . number_format((float) $row['amount'], 2) . "</td>
                </tr>";
            }
        }

        // Pre-formatted earnings table HTML
        $earningsTable = "
        <table style=\"width:100%; border-collapse:collapse; font-size:12px;\">
            <thead>
                <tr style=\"background:#f1f5f9; text-align:left;\">
                    <th style=\"padding:6px 10px; border:1px solid #cbd5e1;\">Earnings</th>
                    <th style=\"padding:6px 10px; border:1px solid #cbd5e1; text-align:right;\">Amount (₹)</th>
                </tr>
            </thead>
            <tbody>{$earningsBodyHtml}
                <tr style=\"background:#f8fafc; font-weight:bold;\">
                    <td style=\"padding:8px 10px; border:1px solid #cbd5e1;\">Gross Earnings</td>
                    <td style=\"padding:8px 10px; border:1px solid #cbd5e1; text-align:right;\">₹" . number_format($gross, 2) . "</td>
                </tr>
            </tbody>
        </table>";

        // Pre-formatted deductions table HTML
        $deductionsTable = "
        <table style=\"width:100%; border-collapse:collapse; font-size:12px;\">
            <thead>
                <tr style=\"background:#f1f5f9; text-align:left;\">
                    <th style=\"padding:6px 10px; border:1px solid #cbd5e1;\">Deductions</th>
                    <th style=\"padding:6px 10px; border:1px solid #cbd5e1; text-align:right;\">Amount (₹)</th>
                </tr>
            </thead>
            <tbody>{$deductionsBodyHtml}
                <tr style=\"background:#f8fafc; font-weight:bold;\">
                    <td style=\"padding:8px 10px; border:1px solid #cbd5e1;\">Total Deductions</td>
                    <td style=\"padding:8px 10px; border:1px solid #cbd5e1; text-align:right;\">₹" . number_format($totalDeductions, 2) . "</td>
                </tr>
            </tbody>
        </table>";

        // Attendance summary block HTML
        $attendanceSummary = "
        <div style=\"display:grid; grid-template-columns:repeat(5, 1fr); gap:8px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:6px; padding:10px; text-align:center; font-size:11px; margin-bottom:12px;\">
            <div><span style=\"color:#64748b;\">Total Days:</span> <strong style=\"color:#1e293b;\">{$totalDays}</strong></div>
            <div><span style=\"color:#64748b;\">Working Days:</span> <strong style=\"color:#1e293b;\">{$workingDays}</strong></div>
            <div><span style=\"color:#64748b;\">Days Worked:</span> <strong style=\"color:#059669;\">{$daysWorked}</strong></div>
            <div><span style=\"color:#64748b;\">LWP / Leaves:</span> <strong style=\"color:#dc2626;\">{$lwpDays}</strong></div>
            <div><span style=\"color:#64748b;\">OT Hours:</span> <strong style=\"color:#2563eb;\">{$otHours}h</strong></div>
        </div>";

        $placeholders = [
            '{{month}}' => $month,
            '{{employee_name}}' => $employee->name,
            '{{employee_id}}' => $employee->emp_code,
            '{{designation}}' => $employee->designation,
            '{{department}}' => $employee->department,
            '{{location}}' => $employee->location,
            '{{firm}}' => $firmName,
            '{{firm_location}}' => $firmLocation,
            '{{base_salary}}' => number_format((float) $employee->salary, 2),
            '{{salary}}' => number_format((float) $employee->salary, 2),
            '{{gross}}' => number_format($gross, 2),
            '{{gross_earnings}}' => number_format($gross, 2),
            '{{total_deductions}}' => number_format($totalDeductions, 2),
            '{{net_payable}}' => number_format($netPayable, 2),
            '{{net_payable_words}}' => $netWords,
            '{{today}}' => Carbon::now()->format('d M Y'),
            '{{joining_date}}' => $employee->joining_date ? Carbon::parse($employee->joining_date)->format('d M Y') : '—',
            
            // Itemized Earnings
            '{{basic}}' => number_format($basic, 2),
            '{{hra}}' => number_format($hra, 2),
            '{{special_allowance}}' => number_format($special, 2),
            '{{ot_pay}}' => number_format($otPay, 2),
            
            // Itemized Deductions
            '{{late_deduction}}' => number_format($lateDed, 2),
            '{{early_deduction}}' => number_format($earlyDed, 2),
            '{{pf}}' => number_format($pf, 2),
            '{{prof_tax}}' => number_format($pt, 2),
            '{{lwp_deduction}}' => number_format($lwpDed, 2),

            // Attendance Variables
            '{{total_days}}' => (string) $totalDays,
            '{{working_days}}' => (string) $workingDays,
            '{{days_worked}}' => (string) $daysWorked,
            '{{lwp_days}}' => (string) $lwpDays,
            '{{half_days}}' => (string) $halfDays,
            '{{late_mins}}' => (string) $lateMins,
            '{{early_mins}}' => (string) $earlyMins,
            '{{ot_mins}}' => (string) $otMins,
            '{{ot_hours}}' => (string) $otHours,

            // Statutory & Bank Details
            '{{bank_name}}' => $bankName,
            '{{bank_account}}' => $bankAccount,
            '{{ifsc_code}}' => $ifsc,
            '{{pan_number}}' => $pan,
            '{{uan_number}}' => $uan,
            '{{pf_number}}' => $pfNo,

            // Component Blocks
            '{{earnings_table}}' => $earningsTable,
            '{{deductions_table}}' => $deductionsTable,
            '{{attendance_summary}}' => $attendanceSummary,
        ];

        // Merge additional custom data
        foreach ($additionalData as $k => $v) {
            $placeholders['{{' . $k . '}}'] = (string) $v;
        }

        return str_replace(array_keys($placeholders), array_values($placeholders), $content);
    }

    public function generateAndSave(DocumentTemplate $template, Employee $employee, string $month, ?User $generator = null, array $additionalData = []): GeneratedDocument
    {
        $renderedHtml = $this->renderTemplate($template, $employee, $month, $additionalData);
        $title = "{$template->name} - {$employee->name} ({$month})";

        return GeneratedDocument::create([
            'template_id' => $template->id,
            'employee_id' => $employee->id,
            'month' => $month,
            'title' => $title,
            'rendered_html' => $renderedHtml,
            'generated_by' => $generator?->id,
        ]);
    }

    /**
     * Convert integer amount to Indian words format.
     */
    protected function numberToWords(int $num): string
    {
        if ($num === 0) {
            return 'Zero';
        }

        $ones = [
            1 => 'One', 2 => 'Two', 3 => 'Three', 4 => 'Four', 5 => 'Five',
            6 => 'Six', 7 => 'Seven', 8 => 'Eight', 9 => 'Nine', 10 => 'Ten',
            11 => 'Eleven', 12 => 'Twelve', 13 => 'Thirteen', 14 => 'Fourteen',
            15 => 'Fifteen', 16 => 'Sixteen', 17 => 'Seventeen', 18 => 'Eighteen',
            19 => 'Nineteen'
        ];
        $tens = [
            2 => 'Twenty', 3 => 'Thirty', 4 => 'Forty', 5 => 'Fifty',
            6 => 'Sixty', 7 => 'Seventy', 8 => 'Eighty', 9 => 'Ninety'
        ];

        $convertBelowThousand = function (int $n) use ($ones, $tens, &$convertBelowThousand): string {
            $str = '';
            if ($n >= 100) {
                $str .= $ones[(int) ($n / 100)] . ' Hundred ';
                $n = $n % 100;
            }
            if ($n >= 20) {
                $str .= $tens[(int) ($n / 10)] . ' ';
                $n = $n % 10;
            }
            if ($n > 0) {
                $str .= $ones[$n] . ' ';
            }
            return trim($str);
        };

        $crore = (int) ($num / 10000000);
        $num %= 10000000;
        $lakh = (int) ($num / 100000);
        $num %= 100000;
        $thousand = (int) ($num / 1000);
        $remainder = $num % 1000;

        $res = '';
        if ($crore > 0) {
            $res .= $convertBelowThousand($crore) . ' Crore ';
        }
        if ($lakh > 0) {
            $res .= $convertBelowThousand($lakh) . ' Lakh ';
        }
        if ($thousand > 0) {
            $res .= $convertBelowThousand($thousand) . ' Thousand ';
        }
        if ($remainder > 0) {
            $res .= $convertBelowThousand($remainder);
        }

        return trim($res);
    }

    /**
     * Resolve the ordered salary components assigned to the employee, matching PayrollService precedence.
     */
    protected function resolveEmployeeComponents(Employee $employee): array
    {
        if ($employee->salary_structure_disabled) {
            return [
                ['name' => 'Consolidated Base', 'type' => 'earning'],
                ['name' => 'Overtime pay', 'type' => 'earning'],
                ['name' => 'Late deduction', 'type' => 'deduction'],
                ['name' => 'Early going deduction', 'type' => 'deduction'],
                ['name' => 'Unpaid leave and absence', 'type' => 'deduction'],
            ];
        }

        if (!empty($employee->custom_salary_structure['components']) && is_array($employee->custom_salary_structure['components'])) {
            return $employee->custom_salary_structure['components'];
        }

        if ($employee->salaryStructure && !empty($employee->salaryStructure->components)) {
            return $employee->salaryStructure->components;
        }

        $globalComponents = SalaryComponent::orderBy('id')->get();
        if ($globalComponents->isNotEmpty()) {
            return $globalComponents->map(fn ($comp) => [
                'name' => $comp->name,
                'type' => $comp->type,
            ])->all();
        }

        SalaryStructure::ensureDefaults();
        $defaultStructure = SalaryStructure::where('is_default', true)->first() ?: SalaryStructure::first();

        return $defaultStructure?->components ?? [];
    }
}
