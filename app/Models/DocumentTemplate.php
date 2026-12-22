<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DocumentTemplate extends Model
{
    protected $fillable = [
        'code',
        'name',
        'type',
        'applies_to',
        'body',
    ];

    public function generatedDocuments()
    {
        return $this->hasMany(GeneratedDocument::class, 'template_id');
    }

    /**
     * Ensure shared Letterhead-Ready HTML templates exist for all companies.
     * Strictly additive via firstOrCreate(): preserves all existing firm-specific templates.
     */
    public static function ensureSharedLetterheadTemplates(): void
    {
        $presets = [
            [
                'code' => 'tpl-lh-salary-slip',
                'name' => 'Letterhead Salary Slip',
                'type' => 'salary_slip',
                'applies_to' => 'all',
                'body' => self::letterheadSalarySlipHtml(),
            ],
            [
                'code' => 'tpl-lh-offer-letter',
                'name' => 'Letterhead Offer Letter',
                'type' => 'offer_letter',
                'applies_to' => 'all',
                'body' => self::letterheadOfferLetterHtml(),
            ],
            [
                'code' => 'tpl-lh-experience-letter',
                'name' => 'Letterhead Experience Letter',
                'type' => 'custom',
                'applies_to' => 'all',
                'body' => self::letterheadExperienceLetterHtml(),
            ],
        ];

        foreach ($presets as $preset) {
            static::firstOrCreate(
                ['code' => $preset['code']],
                $preset
            );
        }
    }

    public static function ensureLetterheadTemplatesForFirm(string $firmName): void
    {
        self::ensureSharedLetterheadTemplates();
    }

    public static function letterheadSalarySlipHtml(): string
    {
        return <<<'HTML'
<div style="font-family: 'Inter', Arial, sans-serif; color: #0f172a; padding: 26mm 14mm 18mm 14mm; max-width: 780px; margin: 0 auto;">
  <div style="text-align: center; border-top: 2px solid #1e293b; border-bottom: 1px solid #cbd5e1; padding: 8px 0; margin-bottom: 16px;">
    <h2 style="margin: 0; font-size: 17px; letter-spacing: 0.04em; text-transform: uppercase;">PAYSLIP FOR {{month}}</h2>
    <div style="font-size: 11px; color: #475569; margin-top: 2px;">{{firm}} • Generated on {{today}}</div>
  </div>

  <table style="width: 100%; border-collapse: collapse; font-size: 12.5px; margin-bottom: 14px;">
    <tr>
      <td style="padding: 5px 8px; border: 1px solid #cbd5e1;"><strong>Employee Name:</strong> {{employee_name}}</td>
      <td style="padding: 5px 8px; border: 1px solid #cbd5e1;"><strong>Employee Code:</strong> {{employee_id}}</td>
    </tr>
    <tr>
      <td style="padding: 5px 8px; border: 1px solid #cbd5e1;"><strong>Designation:</strong> {{designation}}</td>
      <td style="padding: 5px 8px; border: 1px solid #cbd5e1;"><strong>Department:</strong> {{department}}</td>
    </tr>
  </table>

  <div style="margin-bottom: 14px;">{{attendance_summary}}</div>

  <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 14px; margin-bottom: 16px;">
    <div>{{earnings_table}}</div>
    <div>{{deductions_table}}</div>
  </div>

  <div style="background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 6px; padding: 10px 14px; display: flex; justify-content: space-between; align-items: center; margin-bottom: 28px;">
    <div>
      <div style="font-size: 11px; color: #475569; text-transform: uppercase;">Net Payable Salary</div>
      <div style="font-size: 11.5px; color: #334155; margin-top: 2px;">({{net_payable_words}})</div>
    </div>
    <div style="font-size: 18px; font-weight: 800; color: #0f172a;">₹{{net_payable}}</div>
  </div>

  <div style="font-size: 11.5px; color: #475569; margin-top: 28px; text-align: center; border-top: 1px dashed #cbd5e1; padding-top: 10px;">
    <em>This is system generated document does not require signature.</em>
  </div>
</div>
HTML;
    }

    public static function letterheadOfferLetterHtml(): string
    {
        return <<<'HTML'
<div style="font-family: 'Inter', Arial, sans-serif; color: #0f172a; padding: 28mm 16mm 20mm 16mm; max-width: 760px; margin: 0 auto; line-height: 1.6; font-size: 13.5px;">
  <div style="display: flex; justify-content: space-between; margin-bottom: 18px; font-size: 12.5px; color: #475569;">
    <div><strong>Ref:</strong> HR/OFFER/{{employee_id}}</div>
    <div><strong>Date:</strong> {{today}}</div>
  </div>

  <p style="margin: 0 0 12px 0;">To,<br/><strong>{{employee_name}}</strong><br/>Employee ID: {{employee_id}}</p>

  <h3 style="margin: 14px 0; font-size: 15px; text-decoration: underline;">Subject: Offer of Appointment — {{designation}}</h3>

  <p>Dear {{employee_name}},</p>
  <p>We are pleased to offer you the position of <strong>{{designation}}</strong> in the <strong>{{department}}</strong> department at <strong>{{firm}}</strong>.</p>
  <p>Your monthly consolidated compensation will be <strong>₹{{base_salary}}</strong>, subject to applicable Indian statutory norms and company policies. Your date of joining is recorded as <strong>{{joining_date}}</strong>.</p>

  <div style="margin-top: 32px; font-size: 12px; color: #475569; border-top: 1px dashed #cbd5e1; padding-top: 10px;">
    <em>This is system generated document does not require signature.</em>
  </div>
</div>
HTML;
    }

    public static function letterheadExperienceLetterHtml(): string
    {
        return <<<'HTML'
<div style="font-family: 'Inter', Arial, sans-serif; color: #0f172a; padding: 28mm 16mm 20mm 16mm; max-width: 760px; margin: 0 auto; line-height: 1.65; font-size: 13.5px;">
  <div style="text-align: right; font-size: 12.5px; color: #475569; margin-bottom: 20px;">
    <strong>Date:</strong> {{today}}
  </div>

  <h3 style="text-align: center; margin: 0 0 22px 0; font-size: 16px; letter-spacing: 0.04em; text-transform: uppercase; text-decoration: underline;">
    TO WHOMSOEVER IT MAY CONCERN
  </h3>

  <p>This is to certify that <strong>{{employee_name}}</strong> (Employee Code: <strong>{{employee_id}}</strong>) has been associated with <strong>{{firm}}</strong> in the capacity of <strong>{{designation}}</strong> in the <strong>{{department}}</strong> department since <strong>{{joining_date}}</strong>.</p>

  <p>During their tenure with us, we found them sincere, dedicated, and professional in discharging their duties.</p>

  <p>We wish them every success in their future endeavors.</p>

  <div style="margin-top: 36px; font-size: 12px; color: #475569; border-top: 1px dashed #cbd5e1; padding-top: 10px;">
    <em>This is system generated document does not require signature.</em>
  </div>
</div>
HTML;
    }
}
