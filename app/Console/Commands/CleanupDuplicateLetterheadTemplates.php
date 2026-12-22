<?php

namespace App\Console\Commands;

use App\Models\DocumentTemplate;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class CleanupDuplicateLetterheadTemplates extends Command
{
    protected $signature = 'app:cleanup-duplicate-letterhead-templates {--apply : Actually delete confirmed unreferenced legacy duplicate templates after verified backup}';

    protected $description = 'Safely inspect, back up, and optionally remove unreferenced, unmodified legacy per-firm letterhead template duplicates.';

    public function handle(): int
    {
        $candidates = DocumentTemplate::withCount('generatedDocuments')
            ->where(function ($q) {
                $q->where('code', 'like', 'tpl-lh-slip-%')
                  ->orWhere('code', 'like', 'tpl-lh-offer-%')
                  ->orWhere('code', 'like', 'tpl-lh-exp-%');
            })
            ->orderBy('id')
            ->get();

        if ($candidates->isEmpty()) {
            $this->info('No legacy per-firm duplicate letterhead templates found.');
            return self::SUCCESS;
        }

        $canonicalBodies = [
            'slip' => trim(DocumentTemplate::letterheadSalarySlipHtml()),
            'offer' => trim(DocumentTemplate::letterheadOfferLetterHtml()),
            'exp' => trim(DocumentTemplate::letterheadExperienceLetterHtml()),
        ];

        $toDelete = collect();
        $rows = [];

        foreach ($candidates as $tpl) {
            $kind = str_starts_with($tpl->code, 'tpl-lh-slip-')
                ? 'slip'
                : (str_starts_with($tpl->code, 'tpl-lh-offer-') ? 'offer' : 'exp');

            $isUnmodifiedPreset = trim((string) $tpl->body) === ($canonicalBodies[$kind] ?? '');
            $isUnreferenced = (int) $tpl->generated_documents_count === 0;
            $qualifies = $isUnreferenced && $isUnmodifiedPreset;

            if ($qualifies) {
                $toDelete->push($tpl);
                $reason = 'Qualifies: unreferenced legacy per-firm duplicate matching unmodified preset HTML';
            } elseif (!$isUnreferenced) {
                $reason = "Preserved: referenced by {$tpl->generated_documents_count} generated document(s)";
            } else {
                $reason = 'Preserved: template HTML has been customized';
            }

            $rows[] = [
                $tpl->id,
                $tpl->code,
                $tpl->applies_to,
                $tpl->generated_documents_count,
                $isUnmodifiedPreset ? 'No' : 'Yes',
                $qualifies ? 'DELETE' : 'PRESERVE',
                $reason,
            ];
        }

        $this->table(
            ['ID', 'Code', 'Firm', 'Refs', 'Customized', 'Action', 'Reason'],
            $rows
        );

        $this->info("Summary: {$candidates->count()} candidate(s) inspected — {$toDelete->count()} qualify for removal, " . ($candidates->count() - $toDelete->count()) . ' preserved.');

        if (!$this->option('apply')) {
            $this->warn('Dry run only. No changes made. Re-run with --apply to back up and remove qualified duplicates.');
            return self::SUCCESS;
        }

        if ($toDelete->isEmpty()) {
            $this->info('No qualified unreferenced, unmodified duplicate templates to remove.');
            return self::SUCCESS;
        }

        if (!$this->confirm("Proceed to back up and delete {$toDelete->count()} qualified legacy duplicate template(s)?", false)) {
            $this->info('Cleanup aborted by user.');
            return self::SUCCESS;
        }

        $backupPath = 'backups/document_templates_' . now()->format('Ymd_His') . '.json';
        $expectedRecords = json_decode(json_encode($toDelete->values()->toArray()), true);
        if (!is_array($expectedRecords)) {
            $this->error('Failed to normalize template backup records. Aborting without deleting any records.');
            return self::FAILURE;
        }
        $payload = json_encode($expectedRecords, JSON_PRETTY_PRINT);
        if ($payload === false) {
            $this->error('Failed to encode template backup JSON. Aborting without deleting any records.');
            return self::FAILURE;
        }

        try {
            $written = Storage::disk('local')->put($backupPath, $payload);
            if (!$written || !Storage::disk('local')->exists($backupPath)) {
                $this->error('Backup file could not be written or verified. Aborting without deleting any records.');
                return self::FAILURE;
            }

            $verifiedRaw = Storage::disk('local')->get($backupPath);
            $verifiedDecoded = json_decode((string) $verifiedRaw, true);
            if (!is_array($verifiedDecoded) || count($verifiedDecoded) !== count($expectedRecords)) {
                $this->error('Backup verification failed (record count mismatch or invalid JSON). Aborting without deleting any records.');
                return self::FAILURE;
            }

            $expectedById = [];
            foreach ($expectedRecords as $rec) {
                $expectedById[$rec['id']] = $rec;
            }

            $seenIds = [];
            foreach ($verifiedDecoded as $entry) {
                if (!is_array($entry) || !isset($entry['id']) || !isset($expectedById[$entry['id']]) || isset($seenIds[$entry['id']])) {
                    $this->error('Backup verification failed (unexpected or duplicate template ID). Aborting without deleting any records.');
                    return self::FAILURE;
                }

                $expectedEntry = $expectedById[$entry['id']];
                ksort($entry);
                ksort($expectedEntry);

                if ($entry !== $expectedEntry) {
                    $this->error("Backup verification failed (full serialized record mismatch for template ID {$entry['id']}). Aborting without deleting any records.");
                    return self::FAILURE;
                }
                $seenIds[$entry['id']] = true;
            }
        } catch (\Throwable $e) {
            $this->error('Backup failed: ' . $e->getMessage() . '. Aborting without deleting any records.');
            return self::FAILURE;
        }

        $this->info("Verified backup written to storage/app/{$backupPath}");

        $deleted = 0;
        $skipped = 0;
        DB::transaction(function () use ($toDelete, $canonicalBodies, &$deleted, &$skipped) {
            foreach ($toDelete as $tpl) {
                $fresh = DocumentTemplate::withCount('generatedDocuments')->lockForUpdate()->find($tpl->id);
                if (!$fresh) {
                    continue;
                }
                $kind = $this->resolveLegacyKind((string) $fresh->code);
                $stillEligiblePrefix = $kind !== null;
                $stillUnmodified = $stillEligiblePrefix && trim((string) $fresh->body) === ($canonicalBodies[$kind] ?? '');
                $stillUnreferenced = (int) $fresh->generated_documents_count === 0;

                if ($stillEligiblePrefix && $stillUnreferenced && $stillUnmodified) {
                    $fresh->delete();
                    $deleted++;
                } else {
                    $skipped++;
                }
            }
        });

        $this->info("Safely removed {$deleted} legacy duplicate template(s) inside a database transaction" . ($skipped > 0 ? " ({$skipped} preserved after recheck)." : '.'));
        return self::SUCCESS;
    }

    private function resolveLegacyKind(string $code): ?string
    {
        if (str_starts_with($code, 'tpl-lh-slip-')) {
            return 'slip';
        }
        if (str_starts_with($code, 'tpl-lh-offer-')) {
            return 'offer';
        }
        if (str_starts_with($code, 'tpl-lh-exp-')) {
            return 'exp';
        }
        return null;
    }
}
