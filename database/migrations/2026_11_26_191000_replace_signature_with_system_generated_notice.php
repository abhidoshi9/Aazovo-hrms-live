<?php

use App\Models\DocumentTemplate;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $updates = [
            'tpl-lh-salary-slip' => DocumentTemplate::letterheadSalarySlipHtml(),
            'tpl-lh-offer-letter' => DocumentTemplate::letterheadOfferLetterHtml(),
            'tpl-lh-experience-letter' => DocumentTemplate::letterheadExperienceLetterHtml(),
        ];

        foreach ($updates as $code => $body) {
            DB::table('document_templates')
                ->where('code', $code)
                ->update(['body' => $body]);
        }

        // Also update any legacy firm-prefixed letterhead templates that still contain the old signature block
        $legacyPrefixMap = [
            'tpl-lh-slip-' => DocumentTemplate::letterheadSalarySlipHtml(),
            'tpl-lh-offer-' => DocumentTemplate::letterheadOfferLetterHtml(),
            'tpl-lh-exp-' => DocumentTemplate::letterheadExperienceLetterHtml(),
        ];

        foreach ($legacyPrefixMap as $prefix => $body) {
            DB::table('document_templates')
                ->where('code', 'like', $prefix . '%')
                ->where(function ($q) {
                    $q->where('body', 'like', '%Authorised Signatory%')
                      ->orWhere('body', 'like', '%Employee Signature%');
                })
                ->update(['body' => $body]);
        }

        // Update corporate salary slip and offer letter default templates if they still contain Authorized Signatory
        $corporateTpl = DB::table('document_templates')->where('code', 'tpl-salary-corporate')->first();
        if ($corporateTpl && str_contains($corporateTpl->body, 'Authorized Signatory')) {
            $newBody = preg_replace(
                '/<div style="display: flex; justify-content: space-between; align-items: flex-end; padding-top: 24px; border-top: 1px dashed #cbd5e1; font-size: 11px; color: #64748b;">.*?Authorized Signatory<\/span>\s*<\/div>\s*<\/div>/s',
                '<div style="padding-top: 16px; border-top: 1px dashed #cbd5e1; font-size: 11px; color: #64748b; text-align: center;"><p style="margin: 0;"><em>This is system generated document does not require signature.</em></p></div>',
                $corporateTpl->body
            );
            if ($newBody && $newBody !== $corporateTpl->body) {
                DB::table('document_templates')->where('id', $corporateTpl->id)->update(['body' => $newBody]);
            }
        }

        $offerTpl = DB::table('document_templates')->where('code', 'tpl-offer-letter')->first();
        if ($offerTpl && str_contains($offerTpl->body, 'Authorized Signatory')) {
            $newBody = str_replace(
                "<br/><br/>\n<p>Sincerely,<br/><strong>Authorized Signatory</strong><br/>{{firm}}</p>",
                "\n<p style=\"margin-top: 24px; font-size: 12px; color: #475569;\"><em>This is system generated document does not require signature.</em></p>",
                $offerTpl->body
            );
            if ($newBody !== $offerTpl->body) {
                DB::table('document_templates')->where('id', $offerTpl->id)->update(['body' => $newBody]);
            }
        }
    }

    public function down(): void
    {
        // Intentionally left as a no-op.
    }
};
