<?php

namespace App\Services;

use Carbon\Carbon;
use DOMDocument;
use Exception;
use SimpleXMLElement;
use ZipArchive;

class SpreadsheetParserService
{
    /**
     * Parse an uploaded spreadsheet (.xlsx, .csv, .tsv, .txt, HTML-table .xls, SpreadsheetML .xls)
     * into a normalized array of rows (each row is a sequential array of trimmed string cell values).
     */
    public function parseFile(string $filePath, string $originalName): array
    {
        if (!is_readable($filePath)) {
            throw new Exception('Uploaded file could not be read.');
        }

        $rawHeader = file_get_contents($filePath, false, null, 0, 512) ?: '';
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        // 1. OOXML (.xlsx) starts with PK\x03\x04 ZIP header
        if (str_starts_with($rawHeader, "PK\x03\x04")) {
            return $this->parseXlsx($filePath);
        }

        // 2. Legacy binary OLE2 (.xls) check
        if (str_starts_with($rawHeader, "\xD0\xCF\x11\xE0")) {
            throw new Exception(
                'Legacy binary .xls (BIFF8) format is not supported directly. Please open the file in Excel/ZKTeco software and save/export as .xlsx or .csv.'
            );
        }

        $contents = file_get_contents($filePath);
        if ($contents === false || trim($contents) === '') {
            throw new Exception('The uploaded file is empty.');
        }

        $trimmed = ltrim($contents, "\xEF\xBB\xBF\xFF\xFE\xFE\xFF \t\r\n");

        // 3. SpreadsheetML 2003 XML (.xls XML export)
        if (str_contains(substr($trimmed, 0, 1024), '<Workbook') || str_contains(substr($trimmed, 0, 1024), 'schemas-microsoft-com:office:spreadsheet')) {
            return $this->parseSpreadsheetMl($contents);
        }

        // 4. HTML table exported as .xls (very common in ZKTeco / BioTime)
        if (preg_match('/^\s*<(?:!DOCTYPE|html|table|meta)/i', $trimmed) || str_contains(strtolower(substr($trimmed, 0, 2048)), '<table')) {
            return $this->parseHtmlTable($contents);
        }

        // 5. CSV / TSV / Delimited text
        if (in_array($ext, ['csv', 'tsv', 'txt', 'dat', 'xls'], true) || !str_contains($rawHeader, "\0")) {
            return $this->parseDelimited($contents);
        }

        throw new Exception('Unsupported spreadsheet format. Please upload a valid .xlsx, .csv, or XML/HTML .xls file.');
    }

    protected function parseXlsx(string $filePath): array
    {
        $zip = new ZipArchive();
        if ($zip->open($filePath) !== true) {
            throw new Exception('Unable to open .xlsx archive.');
        }

        try {
            $sharedStrings = $this->readXlsxSharedStrings($zip);
            $dateTimeStyleIndices = $this->readXlsxDateTimeStyles($zip);
            $sheetPath = $this->resolveFirstWorksheetPath($zip);
            $sheetXmlStr = $zip->getFromName($sheetPath);
            if ($sheetXmlStr === false) {
                throw new Exception('Could not locate worksheet data inside .xlsx file.');
            }

            $xml = @simplexml_load_string($sheetXmlStr);
            if (!$xml) {
                throw new Exception('Invalid worksheet XML inside .xlsx file.');
            }

            $namespaces = $xml->getNamespaces(true);
            $mainNs = $namespaces[''] ?? 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
            $sheetData = $xml->children($mainNs)->sheetData;
            if (!$sheetData) {
                return [];
            }

            $rows = [];
            foreach ($sheetData->row as $rowNode) {
                $rowCells = [];
                $maxCol = -1;
                $sequentialIdx = 0;

                foreach ($rowNode->c as $cell) {
                    $attrs = $cell->attributes();
                    $ref = (string) ($attrs['r'] ?? '');
                    $colIdx = $ref !== '' ? $this->columnLettersToIndex($ref) : $sequentialIdx;
                    $sequentialIdx = $colIdx + 1;
                    $maxCol = max($maxCol, $colIdx);

                    $type = (string) ($attrs['t'] ?? '');
                    $styleIdx = isset($attrs['s']) ? (int) $attrs['s'] : null;

                    $value = '';
                    if ($type === 's') {
                        $idx = (int) ((string) $cell->v);
                        $value = $sharedStrings[$idx] ?? '';
                    } elseif ($type === 'inlineStr') {
                        $value = $this->extractInlineString($cell);
                    } elseif ($type === 'str' || $type === 'e') {
                        $value = (string) $cell->v;
                    } elseif ($type === 'b') {
                        $value = ((string) $cell->v) === '1' ? 'TRUE' : 'FALSE';
                    } else {
                        $raw = (string) $cell->v;
                        if ($raw !== '' && is_numeric($raw) && $styleIdx !== null && isset($dateTimeStyleIndices[$styleIdx])) {
                            $value = $this->formatExcelSerial((float) $raw, $dateTimeStyleIndices[$styleIdx]);
                        } else {
                            $value = $raw;
                        }
                    }

                    $rowCells[$colIdx] = trim($value);
                }

                if ($maxCol >= 0) {
                    $dense = [];
                    for ($i = 0; $i <= $maxCol; $i++) {
                        $dense[] = $rowCells[$i] ?? '';
                    }
                    if ($this->rowHasAnyContent($dense)) {
                        $rows[] = $dense;
                    }
                }
            }

            return $rows;
        } finally {
            $zip->close();
        }
    }

    protected function readXlsxSharedStrings(ZipArchive $zip): array
    {
        $xmlStr = $zip->getFromName('xl/sharedStrings.xml');
        if ($xmlStr === false) {
            return [];
        }

        $xml = @simplexml_load_string($xmlStr);
        if (!$xml) {
            return [];
        }

        $strings = [];
        foreach ($xml->si as $si) {
            if (isset($si->t)) {
                $strings[] = (string) $si->t;
            } else {
                $combined = '';
                foreach ($si->r as $r) {
                    $combined .= (string) ($r->t ?? '');
                }
                $strings[] = $combined;
            }
        }
        return $strings;
    }

    protected function extractInlineString(SimpleXMLElement $cell): string
    {
        if (isset($cell->is->t)) {
            return (string) $cell->is->t;
        }
        $text = '';
        if (isset($cell->is->r)) {
            foreach ($cell->is->r as $r) {
                $text .= (string) ($r->t ?? '');
            }
        }
        return $text;
    }

    protected function readXlsxDateTimeStyles(ZipArchive $zip): array
    {
        $stylesStr = $zip->getFromName('xl/styles.xml');
        if ($stylesStr === false) {
            return [];
        }

        $xml = @simplexml_load_string($stylesStr);
        if (!$xml) {
            return [];
        }

        $customFmts = [];
        if (isset($xml->numFmts->numFmt)) {
            foreach ($xml->numFmts->numFmt as $fmt) {
                $attrs = $fmt->attributes();
                $customFmts[(int) $attrs['numFmtId']] = strtolower((string) $attrs['formatCode']);
            }
        }

        // Standard OOXML date/time numFmtIds:
        // 14..17 date, 18..21 time, 22 datetime, 45..47 time/duration
        $styleKinds = [];
        if (isset($xml->cellXfs->xf)) {
            $idx = 0;
            foreach ($xml->cellXfs->xf as $xf) {
                $numFmtId = (int) ($xf->attributes()['numFmtId'] ?? 0);
                if (in_array($numFmtId, [14, 15, 16, 17], true)) {
                    $styleKinds[$idx] = 'date';
                } elseif (in_array($numFmtId, [18, 19, 20, 21, 45, 46, 47], true)) {
                    $styleKinds[$idx] = 'time';
                } elseif ($numFmtId === 22) {
                    $styleKinds[$idx] = 'datetime';
                } elseif (isset($customFmts[$numFmtId])) {
                    $code = preg_replace('/"[^"]*"|\[[^\]]*\]/', '', $customFmts[$numFmtId]);
                    $hasDate = (bool) preg_match('/[ymd]/', $code);
                    $hasTime = (bool) preg_match('/[hs]/', $code);
                    if ($hasDate && $hasTime) {
                        $styleKinds[$idx] = 'datetime';
                    } elseif ($hasDate) {
                        $styleKinds[$idx] = 'date';
                    } elseif ($hasTime) {
                        $styleKinds[$idx] = 'time';
                    }
                }
                $idx++;
            }
        }

        return $styleKinds;
    }

    protected function formatExcelSerial(float $serial, string $kind): string
    {
        // Excel epoch starts at 1899-12-30 (accounting for Excel's 1900 leap year bug for serials >= 60)
        $days = (int) floor($serial);
        $fraction = max(0.0, $serial - $days);
        $seconds = (int) round($fraction * 86400);
        if ($seconds >= 86400) {
            $days++;
            $seconds -= 86400;
        }

        $timePart = sprintf(
            '%02d:%02d:%02d',
            intdiv($seconds, 3600),
            intdiv($seconds % 3600, 60),
            $seconds % 60
        );

        if ($kind === 'time' || $days === 0) {
            return substr($timePart, 0, 5);
        }

        $date = Carbon::create(1899, 12, 30, 0, 0, 0)->addDays($days);
        if ($kind === 'datetime' || $fraction > 0) {
            return $date->format('Y-m-d') . ' ' . $timePart;
        }

        return $date->format('Y-m-d');
    }

    protected function resolveFirstWorksheetPath(ZipArchive $zip): string
    {
        $wbXml = $zip->getFromName('xl/workbook.xml');
        $relsXml = $zip->getFromName('xl/_rels/workbook.xml.rels');

        if ($wbXml !== false && $relsXml !== false) {
            $wb = @simplexml_load_string($wbXml);
            $rels = @simplexml_load_string($relsXml);
            if ($wb && $rels && isset($wb->sheets->sheet[0])) {
                $rId = (string) ($wb->sheets->sheet[0]->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'] ?? '');
                if ($rId !== '') {
                    foreach ($rels->Relationship as $rel) {
                        if ((string) $rel['Id'] === $rId) {
                            $target = ltrim((string) $rel['Target'], '/');
                            return str_starts_with($target, 'xl/') ? $target : 'xl/' . $target;
                        }
                    }
                }
            }
        }

        return 'xl/worksheets/sheet1.xml';
    }

    protected function columnLettersToIndex(string $cellRef): int
    {
        if (!preg_match('/^([A-Za-z]+)/', $cellRef, $m)) {
            return 0;
        }
        $letters = strtoupper($m[1]);
        $index = 0;
        for ($i = 0; $i < strlen($letters); $i++) {
            $index = $index * 26 + (ord($letters[$i]) - ord('A') + 1);
        }
        return $index - 1;
    }

    protected function parseHtmlTable(string $html): array
    {
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();

        $rows = [];
        foreach ($dom->getElementsByTagName('tr') as $tr) {
            $cells = [];
            foreach ($tr->childNodes as $child) {
                $tag = strtolower($child->nodeName);
                if ($tag === 'td' || $tag === 'th') {
                    $cells[] = trim(preg_replace('/\s+/u', ' ', $child->textContent));
                }
            }
            if ($this->rowHasAnyContent($cells)) {
                $rows[] = $cells;
            }
        }

        return $rows;
    }

    protected function parseSpreadsheetMl(string $xmlContent): array
    {
        $xml = @simplexml_load_string($xmlContent);
        if (!$xml) {
            throw new Exception('Unable to parse SpreadsheetML XML file.');
        }

        $ns = 'urn:schemas-microsoft-com:office:spreadsheet';
        $xml->registerXPathNamespace('ss', $ns);
        $rowNodes = $xml->xpath('//ss:Worksheet[1]/ss:Table/ss:Row') ?: $xml->xpath('//Row');
        if (!$rowNodes) {
            return [];
        }

        $rows = [];
        foreach ($rowNodes as $rowNode) {
            $rowCells = [];
            $colIdx = 0;
            foreach ($rowNode->children($ns)->Cell as $cell) {
                $ssAttrs = $cell->attributes($ns);
                if (isset($ssAttrs['Index'])) {
                    $colIdx = max(0, (int) $ssAttrs['Index'] - 1);
                }
                $val = '';
                foreach ($cell->children($ns)->Data as $data) {
                    $val = trim((string) $data);
                }
                $rowCells[$colIdx] = $val;
                $colIdx++;
            }
            if (!empty($rowCells)) {
                $maxCol = max(array_keys($rowCells));
                $dense = [];
                for ($i = 0; $i <= $maxCol; $i++) {
                    $dense[] = $rowCells[$i] ?? '';
                }
                if ($this->rowHasAnyContent($dense)) {
                    $rows[] = $dense;
                }
            }
        }

        return $rows;
    }

    protected function parseDelimited(string $contents): array
    {
        $contents = preg_replace('/^\xEF\xBB\xBF/', '', $contents);
        $lines = preg_split('/\r\n|\n|\r/', $contents);
        $sampleLines = array_slice(array_filter($lines, fn ($l) => trim($l) !== ''), 0, 5);
        $delimiter = $this->detectDelimiter($sampleLines);

        $rows = [];
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $contents);
        rewind($handle);

        while (($data = fgetcsv($handle, 0, $delimiter)) !== false) {
            $cleaned = array_map(fn ($v) => trim((string) $v), $data);
            if ($this->rowHasAnyContent($cleaned)) {
                $rows[] = $cleaned;
            }
        }
        fclose($handle);

        return $rows;
    }

    protected function detectDelimiter(array $sampleLines): string
    {
        $candidates = [',', "\t", ';', '|'];
        $best = ',';
        $bestScore = -1;

        foreach ($candidates as $delim) {
            $counts = array_map(fn ($line) => substr_count($line, $delim), $sampleLines);
            $total = array_sum($counts);
            if ($total > $bestScore) {
                $bestScore = $total;
                $best = $delim;
            }
        }

        return $best;
    }

    protected function rowHasAnyContent(array $cells): bool
    {
        foreach ($cells as $c) {
            if (trim((string) $c) !== '') {
                return true;
            }
        }
        return false;
    }
}
