<?php

namespace App\Services;

use App\Models\AttendanceImportBatch;
use App\Models\AttendancePunch;
use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\EmployeeDeviceMapping;
use App\Models\User;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class AttendanceImportService
{
    protected SpreadsheetParserService $parser;
    protected AttendanceService $attendanceService;
    protected AuditService $auditService;

    public function __construct(
        SpreadsheetParserService $parser,
        AttendanceService $attendanceService,
        AuditService $auditService
    ) {
        $this->parser = $parser;
        $this->attendanceService = $attendanceService;
        $this->auditService = $auditService;
    }

    public function normalizeDeviceCode(?string $code): string
    {
        $clean = strtoupper(trim((string) $code));
        return $clean !== '' ? $clean : 'DEFAULT';
    }

    /**
     * Step 1: Parse uploaded Excel/CSV file, normalize ZKT rows, validate mappings & duplicates, and persist preview batch.
     */
    public function previewExcelUpload(
        UploadedFile $file,
        User $user,
        string $deviceCode = 'DEFAULT',
        string $duplicateStrategy = 'skip',
        ?string $ipAddress = null,
        ?string $reportDate = null,
        bool $forceReportDate = false
    ): AttendanceImportBatch {
        $deviceCode = $this->normalizeDeviceCode($deviceCode);
        $duplicateStrategy = in_array($duplicateStrategy, ['skip', 'overwrite'], true) ? $duplicateStrategy : 'skip';

        $realPath = $file->getRealPath();
        $originalName = $file->getClientOriginalName() ?: 'attendance_import.xlsx';
        $fileHash = hash_file('sha256', $realPath);

        $rawRows = $this->parser->parseFile($realPath, $originalName);
        if (empty($rawRows)) {
            throw new Exception('No data rows found in uploaded file.');
        }

        $effectiveReportDate = $this->parseDateValue($reportDate)
            ?: $this->detectReportDate($rawRows, $originalName);

        $normalized = $this->normalizeSpreadsheetRows($rawRows, $deviceCode, $effectiveReportDate, $forceReportDate);
        $evaluation = $this->evaluateNormalizedRows(
            $normalized['rows'],
            $deviceCode,
            $duplicateStrategy,
            $fileHash
        );

        $batchCode = 'IMP-' . now()->format('Ymd-His') . '-' . strtoupper(substr(md5(uniqid('', true)), 0, 4));

        $batch = AttendanceImportBatch::create([
            'batch_code' => $batchCode,
            'source_channel' => 'excel_upload',
            'device_code' => $deviceCode,
            'file_name' => $originalName,
            'file_hash' => $fileHash,
            'duplicate_strategy' => $duplicateStrategy,
            'status' => 'previewed',
            'total_rows' => $evaluation['summary']['total_rows'],
            'valid_rows' => $evaluation['summary']['valid_rows'],
            'imported_rows' => 0,
            'skipped_duplicates' => $evaluation['summary']['duplicate_rows'],
            'unmatched_rows' => $evaluation['summary']['unmatched_rows'],
            'invalid_rows' => $evaluation['summary']['invalid_rows'],
            'preview_payload' => [
                'detected_mode' => $normalized['mode'],
                'detected_columns' => $normalized['columns'],
                'report_date' => $effectiveReportDate,
                'force_report_date' => $forceReportDate,
                'normalized_rows' => $normalized['rows'],
                'rows' => $evaluation['rows'],
            ],
            'error_summary' => [
                'previous_upload' => $evaluation['previous_upload'],
                'unmatched_device_ids' => $evaluation['unmatched_device_ids'],
                'report_date' => $effectiveReportDate,
                'summary' => $evaluation['summary'],
            ],
            'uploaded_by' => $user->id,
        ]);

        $this->auditService->log(
            'Attendance Import Previewed',
            'Attendance',
            "Previewed ZKT Excel attendance file '{$originalName}' ({$batchCode}): {$evaluation['summary']['valid_rows']} valid, {$evaluation['summary']['unmatched_rows']} unmatched, {$evaluation['summary']['duplicate_rows']} duplicates, {$evaluation['summary']['invalid_rows']} invalid.",
            $user,
            null,
            ['batch_id' => $batch->id, 'batch_code' => $batchCode, 'summary' => $evaluation['summary']],
            $ipAddress
        );

        return $batch->fresh('uploader');
    }

    /**
     * Re-run validation on a previewed batch (e.g. after quick-mapping unmatched Device Employee IDs).
     */
    public function repreviewBatch(AttendanceImportBatch $batch, ?string $duplicateStrategy = null): AttendanceImportBatch
    {
        if ($batch->status === 'completed') {
            return $batch;
        }

        $strategy = $duplicateStrategy && in_array($duplicateStrategy, ['skip', 'overwrite'], true)
            ? $duplicateStrategy
            : ($batch->duplicate_strategy ?: 'skip');

        $payload = $batch->preview_payload ?: [];
        $normalizedRows = $payload['normalized_rows'] ?? [];

        $evaluation = $this->evaluateNormalizedRows(
            $normalizedRows,
            $batch->device_code,
            $strategy,
            $batch->file_hash,
            $batch->id
        );

        $batch->update([
            'duplicate_strategy' => $strategy,
            'total_rows' => $evaluation['summary']['total_rows'],
            'valid_rows' => $evaluation['summary']['valid_rows'],
            'skipped_duplicates' => $evaluation['summary']['duplicate_rows'],
            'unmatched_rows' => $evaluation['summary']['unmatched_rows'],
            'invalid_rows' => $evaluation['summary']['invalid_rows'],
            'preview_payload' => [
                'detected_mode' => $payload['detected_mode'] ?? 'summary',
                'detected_columns' => $payload['detected_columns'] ?? [],
                'report_date' => $payload['report_date'] ?? null,
                'force_report_date' => $payload['force_report_date'] ?? false,
                'normalized_rows' => $normalizedRows,
                'rows' => $evaluation['rows'],
            ],
            'error_summary' => [
                'previous_upload' => $evaluation['previous_upload'],
                'unmatched_device_ids' => $evaluation['unmatched_device_ids'],
                'report_date' => $payload['report_date'] ?? null,
                'summary' => $evaluation['summary'],
            ],
        ]);

        return $batch->fresh('uploader');
    }

    /**
     * Step 2: Commit valid rows from preview into existing attendance_records & attendance_punches tables.
     * Supports future direct device integration via the same normalized row ingestion path.
     */
    public function commitBatch(
        AttendanceImportBatch $batch,
        User $user,
        ?string $duplicateStrategy = null,
        ?array $selectedRowKeys = null,
        ?string $ipAddress = null
    ): array {
        if ($batch->status === 'completed') {
            throw new Exception("Import batch {$batch->batch_code} has already been imported.");
        }

        $batch = $this->repreviewBatch($batch, $duplicateStrategy);
        $rows = $batch->preview_payload['rows'] ?? [];
        $strategy = $batch->duplicate_strategy ?: 'skip';

        $selectedLookup = null;
        if (is_array($selectedRowKeys)) {
            $selectedLookup = array_flip(array_map('strval', $selectedRowKeys));
        }

        $importedCount = 0;
        $skippedDuplicateCount = 0;
        $unmatchedCount = 0;
        $invalidCount = 0;
        $committedRows = [];

        DB::transaction(function () use (
            &$rows,
            $batch,
            $strategy,
            $selectedLookup,
            $ipAddress,
            &$importedCount,
            &$skippedDuplicateCount,
            &$unmatchedCount,
            &$invalidCount,
            &$committedRows
        ) {
            foreach ($rows as &$row) {
                $status = $row['status'] ?? 'invalid';

                if ($status === 'unmatched') {
                    $unmatchedCount++;
                    continue;
                }
                if ($status === 'invalid') {
                    $invalidCount++;
                    continue;
                }
                if ($status === 'duplicate_in_file' || $status === 'duplicate_existing') {
                    $skippedDuplicateCount++;
                    continue;
                }
                if ($status !== 'valid') {
                    $invalidCount++;
                    continue;
                }

                if ($selectedLookup !== null && !isset($selectedLookup[(string) $row['row_key']])) {
                    continue;
                }

                $emp = Employee::with(['firm', 'policy', 'shift'])->find($row['crm_employee_id']);
                if (!$emp) {
                    $row['status'] = 'unmatched';
                    $row['error'] = 'Mapped CRM employee no longer exists.';
                    $unmatchedCount++;
                    continue;
                }

                $dateStr = $row['date'];
                $inTime = $row['in_time'] ?: null;
                $outTime = $row['out_time'] ?: null;
                $reportStatus = $row['report_status'] ?? null;
                $devCode = $row['device_code'] ?: $batch->device_code;
                $devEmpId = $row['device_employee_id'];

                // Guard against race-condition or concurrent duplicate commits
                $existingRecord = AttendanceRecord::where('employee_id', $emp->id)
                    ->where('date', $dateStr)
                    ->first();

                if ($strategy === 'skip' && $this->hasRecordedAttendance($emp->id, $dateStr, $existingRecord)) {
                    $row['status'] = 'duplicate_existing';
                    $row['error'] = 'Duplicate prevented: attendance already exists for this employee & date.';
                    $skippedDuplicateCount++;
                    continue;
                }

                $punchList = !empty($row['punches']) && is_array($row['punches'])
                    ? $row['punches']
                    : array_values(array_filter([
                        $inTime ? ['time' => $inTime, 'type' => 'in'] : null,
                        $outTime ? ['time' => $outTime, 'type' => 'out'] : null,
                    ]));

                $recordedPunchesForRow = 0;
                foreach ($punchList as $punchItem) {
                    $pTime = $punchItem['time'] ?? null;
                    $pType = in_array($punchItem['type'] ?? '', ['in', 'out'], true) ? $punchItem['type'] : 'in';
                    if (!$pTime) {
                        continue;
                    }

                    $punchDateTime = Carbon::parse("{$dateStr} {$pTime}")->format('Y-m-d H:i:s');
                    $externalKey = $this->buildExternalPunchKey($devCode, $emp->id, $punchDateTime, $pType);

                    $existingPunch = AttendancePunch::where('external_punch_key', $externalKey)->first();
                    if ($existingPunch) {
                        if ($strategy === 'skip') {
                            continue;
                        }
                        $existingPunch->update([
                            'import_batch_id' => $batch->id,
                            'device_code' => $devCode,
                            'device_employee_id' => $devEmpId,
                            'source' => 'ZKT Excel',
                            'geo_status' => 'Device Import',
                        ]);
                        $recordedPunchesForRow++;
                    } else {
                        AttendancePunch::create([
                            'employee_id' => $emp->id,
                            'punch_time' => $punchDateTime,
                            'type' => $pType,
                            'source' => 'ZKT Excel',
                            'device_code' => $devCode,
                            'device_employee_id' => $devEmpId,
                            'import_batch_id' => $batch->id,
                            'external_punch_key' => $externalKey,
                            'latitude' => null,
                            'longitude' => null,
                            'geo_status' => 'Device Import',
                            'ip_address' => $ipAddress ?: '127.0.0.1',
                        ]);
                        $recordedPunchesForRow++;
                    }
                }

                if (!empty($punchList) && $recordedPunchesForRow === 0 && $strategy === 'skip') {
                    $row['status'] = 'duplicate_existing';
                    $row['error'] = 'Duplicate punches already present in system.';
                    $skippedDuplicateCount++;
                    continue;
                }

                // Reuse core HRMS AttendanceService evaluation so holidays, weekly offs, leaves,
                // grace rules, late/early/OT minutes, and AR exemptions remain 100% intact.
                $eval = $this->attendanceService->evaluateDayStatus($emp, $dateStr, $inTime, $outTime);

                // If ZKT report explicitly marked a non-punch day (e.g. LEAVE / HOLIDAY / WO) and
                // no CRM holiday/weekly-off/approved-leave already superseded it, apply report marker cleanly.
                if (empty($punchList) && $reportStatus === 'On leave' && !$eval['is_holiday'] && !$eval['is_weekly_off'] && !$eval['is_on_leave']) {
                    $eval['status'] = 'On leave';
                    $eval['code'] = 'L';
                    $eval['pill_class'] = 'pill-leave';
                    $eval['is_on_leave'] = true;
                    $eval['is_absent'] = false;
                    $eval['leave_reason'] = 'ZKT Report: LEAVE';
                } elseif (empty($punchList) && $reportStatus === 'Holiday' && !$eval['is_holiday']) {
                    $eval['status'] = 'Holiday';
                    $eval['code'] = 'HOL';
                    $eval['pill_class'] = 'pill-holiday';
                    $eval['is_holiday'] = true;
                    $eval['is_absent'] = false;
                    $eval['holiday_name'] = 'ZKT Report: HOLIDAY';
                } elseif (empty($punchList) && $reportStatus === 'Weekly off' && !$eval['is_holiday'] && !$eval['is_weekly_off']) {
                    $eval['status'] = 'Weekly off';
                    $eval['code'] = 'WO';
                    $eval['pill_class'] = 'pill-off';
                    $eval['is_weekly_off'] = true;
                    $eval['is_absent'] = false;
                }

                AttendanceRecord::updateOrCreate(
                    ['employee_id' => $emp->id, 'date' => $dateStr],
                    [
                        'punch_in' => $eval['in_time'],
                        'punch_out' => $eval['out_time'],
                        'worked_mins' => $eval['worked_mins'],
                        'worked_hours' => $eval['worked_hours'],
                        'late_mins' => $eval['late_mins'],
                        'early_mins' => $eval['early_mins'],
                        'ot_mins' => $eval['ot_mins'],
                        'approved_early' => $eval['approved_early'] ?? false,
                        'approved_late' => $eval['approved_late'] ?? false,
                        'status' => $eval['status'],
                        'code' => $eval['code'],
                        'pill_class' => $eval['pill_class'],
                        'source' => 'ZKT Excel',
                        'geo_status' => 'Device Import',
                        'shift_time' => $eval['shift_time'],
                        'is_holiday' => $eval['is_holiday'],
                        'is_weekly_off' => $eval['is_weekly_off'],
                        'is_on_leave' => $eval['is_on_leave'],
                        'is_half_day' => $eval['is_half_day'],
                        'is_absent' => $eval['is_absent'],
                        'is_msp' => $eval['is_msp'],
                        'is_present' => $eval['is_present'],
                        'leave_reason' => $eval['leave_reason'],
                        'holiday_name' => $eval['holiday_name'],
                    ]
                );

                $row['status'] = 'imported';
                $row['evaluated_status'] = $eval['status'];
                $row['error'] = null;
                $importedCount++;
                $committedRows[] = $row;
            }
            unset($row);
        });

        $finalStatus = $importedCount > 0
            ? (($unmatchedCount > 0 || $invalidCount > 0) ? 'partial' : 'completed')
            : 'completed';

        $payload = $batch->preview_payload ?: [];
        $payload['rows'] = $rows;

        $batch->update([
            'status' => $finalStatus,
            'imported_rows' => $importedCount,
            'skipped_duplicates' => $skippedDuplicateCount,
            'unmatched_rows' => $unmatchedCount,
            'invalid_rows' => $invalidCount,
            'preview_payload' => $payload,
            'committed_at' => now(),
        ]);

        $this->auditService->log(
            'Attendance Excel Imported',
            'Attendance',
            "Imported {$importedCount} attendance record(s) from '{$batch->file_name}' ({$batch->batch_code}). Skipped duplicates: {$skippedDuplicateCount}, unmatched: {$unmatchedCount}, invalid: {$invalidCount}.",
            $user,
            null,
            [
                'batch_id' => $batch->id,
                'batch_code' => $batch->batch_code,
                'imported' => $importedCount,
                'skipped_duplicates' => $skippedDuplicateCount,
                'unmatched' => $unmatchedCount,
                'invalid' => $invalidCount,
            ],
            $ipAddress
        );

        return [
            'batch' => $batch->fresh('uploader'),
            'imported_count' => $importedCount,
            'skipped_duplicates' => $skippedDuplicateCount,
            'unmatched_count' => $unmatchedCount,
            'invalid_count' => $invalidCount,
        ];
    }

    /**
     * Normalize raw spreadsheet matrix into ZKT daily/punch records.
     */
    public function normalizeSpreadsheetRows(
        array $rawRows,
        string $defaultDeviceCode,
        ?string $reportDate = null,
        bool $forceReportDate = false
    ): array {
        $headerMeta = $this->locateHeaderRow($rawRows);
        $headerRowIdx = $headerMeta['row_index'];
        $colMap = $headerMeta['columns'];

        $hasIdCol = isset($colMap['device_employee_id']);
        $hasTimeContext = isset($colMap['in_time']) || isset($colMap['out_time']) || isset($colMap['datetime']);
        if (!$hasIdCol || (!$hasTimeContext && !isset($colMap['date']) && !$reportDate)) {
            throw new Exception(
                'Could not detect ZKT attendance columns. Expected columns like Employee ID / AC-No, First Punch / Clock In, Last Punch / Clock Out or Date/Time.'
            );
        }

        $isSummaryMode = isset($colMap['in_time']) || isset($colMap['out_time']);
        $dataRows = array_slice($rawRows, $headerRowIdx + 1);

        if ($isSummaryMode) {
            $normalized = [];
            $seenKeys = [];

            foreach ($dataRows as $offset => $cells) {
                $rowNum = $headerRowIdx + 2 + $offset;
                $devEmpId = $this->normalizeDeviceEmployeeId((string) ($cells[$colMap['device_employee_id']] ?? ''));
                $empName = isset($colMap['employee_name']) ? trim((string) ($cells[$colMap['employee_name']] ?? '')) : '';
                $rowDevCode = isset($colMap['device_code'])
                    ? $this->normalizeDeviceCode((string) ($cells[$colMap['device_code']] ?? ''))
                    : $defaultDeviceCode;
                if ($rowDevCode === '') {
                    $rowDevCode = $defaultDeviceCode;
                }

                $rawDate = isset($colMap['date']) ? ($cells[$colMap['date']] ?? '') : '';
                $rawIn = isset($colMap['in_time']) ? ($cells[$colMap['in_time']] ?? '') : '';
                $rawOut = isset($colMap['out_time']) ? ($cells[$colMap['out_time']] ?? '') : '';
                $rawDatetime = isset($colMap['datetime']) ? ($cells[$colMap['datetime']] ?? '') : '';

                // Extract date from row or fall back / override with selected Report Date
                $rowParsedDate = $this->parseDateValue($rawDate) ?: $this->parseDateValue($rawDatetime);
                $parsedDate = ($forceReportDate && $reportDate) ? $reportDate : ($rowParsedDate ?: $reportDate);

                $statusMarker = $this->parseStatusMarker((string) $rawIn, (string) $rawOut);
                $inParsed = $statusMarker ? null : $this->parseTimeValue($rawIn);
                $outParsed = $statusMarker ? null : $this->parseTimeValue($rawOut);

                // Ignore completely blank/total rows
                if ($devEmpId === '' && $rowParsedDate === null && $inParsed === null && $outParsed === null && $statusMarker === null) {
                    continue;
                }

                // Skip ZKTeco report footer/summary lines if device ID is "Total"
                if (in_array(strtolower($devEmpId), ['total', 'grand total', 'summary'], true)) {
                    continue;
                }

                $preStatus = null;
                $preError = null;

                if ($devEmpId === '') {
                    $preStatus = 'invalid';
                    $preError = 'Missing ZKT Device Employee ID.';
                } elseif ($parsedDate === null) {
                    $preStatus = 'invalid';
                    $preError = "Invalid or missing date ('{$rawDate}'). Please select a Report Date.";
                } elseif (!$statusMarker && trim((string) $rawIn) !== '' && $inParsed === null) {
                    $preStatus = 'invalid';
                    $preError = "Invalid First Punch / Clock In value ('{$rawIn}').";
                } elseif (!$statusMarker && trim((string) $rawOut) !== '' && $outParsed === null) {
                    $preStatus = 'invalid';
                    $preError = "Invalid Last Punch / Clock Out value ('{$rawOut}').";
                } elseif (!$statusMarker && $inParsed === null && $outParsed === null) {
                    $preStatus = 'invalid';
                    $preError = 'Both First Punch / Clock In and Last Punch / Clock Out times are missing.';
                } else {
                    $dupKey = strtolower($rowDevCode . '|' . $devEmpId . '|' . $parsedDate);
                    if (isset($seenKeys[$dupKey])) {
                        $preStatus = 'duplicate_in_file';
                        $preError = "Duplicate entry in Excel file (first seen at row {$seenKeys[$dupKey]}).";
                    } else {
                        $seenKeys[$dupKey] = $rowNum;
                    }
                }

                $punches = [];
                if ($inParsed !== null) {
                    $punches[] = ['time' => $inParsed, 'type' => 'in'];
                }
                if ($outParsed !== null) {
                    $punches[] = ['time' => $outParsed, 'type' => 'out'];
                }

                $normalized[] = [
                    'row_key' => "summary_{$rowNum}",
                    'source_row_numbers' => [$rowNum],
                    'device_code' => $rowDevCode,
                    'device_employee_id' => $devEmpId,
                    'file_employee_name' => $empName,
                    'date' => $parsedDate,
                    'in_time' => $inParsed,
                    'out_time' => $outParsed,
                    'report_status' => $statusMarker,
                    'punches' => $punches,
                    'pre_status' => $preStatus,
                    'pre_error' => $preError,
                ];
            }

            return [
                'mode' => 'summary',
                'columns' => $colMap,
                'rows' => $normalized,
            ];
        }

        // Raw Punch Transaction Log mode (each row is one punch event; multiple rows per employee/day)
        $grouped = [];
        $extraRows = [];
        $seenPunchTimestamps = [];

        foreach ($dataRows as $offset => $cells) {
            $rowNum = $headerRowIdx + 2 + $offset;
            $devEmpId = $this->normalizeDeviceEmployeeId((string) ($cells[$colMap['device_employee_id']] ?? ''));
            $empName = isset($colMap['employee_name']) ? trim((string) ($cells[$colMap['employee_name']] ?? '')) : '';
            $rowDevCode = isset($colMap['device_code'])
                ? $this->normalizeDeviceCode((string) ($cells[$colMap['device_code']] ?? ''))
                : $defaultDeviceCode;
            if ($rowDevCode === '') {
                $rowDevCode = $defaultDeviceCode;
            }

            $rawDate = isset($colMap['date']) ? ($cells[$colMap['date']] ?? '') : '';
            $rawDt = isset($colMap['datetime']) ? ($cells[$colMap['datetime']] ?? '') : '';
            $rawState = isset($colMap['punch_state']) ? trim((string) ($cells[$colMap['punch_state']] ?? '')) : '';

            $rowParsedDate = $this->parseDateValue($rawDate) ?: $this->parseDateValue($rawDt);
            $parsedDate = ($forceReportDate && $reportDate) ? $reportDate : ($rowParsedDate ?: $reportDate);
            $parsedTime = $this->parseTimeValue($rawDt) ?: $this->parseTimeValue($rawDate);

            if ($devEmpId === '' && $parsedDate === null && $parsedTime === null) {
                continue;
            }

            if ($devEmpId === '' || $parsedDate === null || $parsedTime === null) {
                $reason = $devEmpId === ''
                    ? 'Missing ZKT Device Employee ID.'
                    : ($parsedDate === null ? "Invalid or missing date ('" . ($rawDate ?: $rawDt) . "')." : "Invalid or missing punch time ('" . ($rawDt ?: $rawDate) . "').");

                $extraRows[] = [
                    'row_key' => "raw_invalid_{$rowNum}",
                    'source_row_numbers' => [$rowNum],
                    'device_code' => $rowDevCode,
                    'device_employee_id' => $devEmpId,
                    'file_employee_name' => $empName,
                    'date' => $parsedDate,
                    'in_time' => $parsedTime,
                    'out_time' => null,
                    'punches' => [],
                    'pre_status' => 'invalid',
                    'pre_error' => $reason,
                ];
                continue;
            }

            $stateType = $this->parsePunchState($rawState);
            $exactKey = strtolower($rowDevCode . '|' . $devEmpId . '|' . $parsedDate . '|' . $parsedTime . '|' . ($stateType ?: 'any'));
            if (isset($seenPunchTimestamps[$exactKey])) {
                $extraRows[] = [
                    'row_key' => "raw_dup_{$rowNum}",
                    'source_row_numbers' => [$rowNum],
                    'device_code' => $rowDevCode,
                    'device_employee_id' => $devEmpId,
                    'file_employee_name' => $empName,
                    'date' => $parsedDate,
                    'in_time' => $parsedTime,
                    'out_time' => null,
                    'punches' => [],
                    'pre_status' => 'duplicate_in_file',
                    'pre_error' => "Duplicate punch timestamp '{$parsedDate} {$parsedTime}' in file (first seen at row {$seenPunchTimestamps[$exactKey]}).",
                ];
                continue;
            }
            $seenPunchTimestamps[$exactKey] = $rowNum;

            $groupKey = strtolower($rowDevCode . '|' . $devEmpId . '|' . $parsedDate);
            if (!isset($grouped[$groupKey])) {
                $grouped[$groupKey] = [
                    'device_code' => $rowDevCode,
                    'device_employee_id' => $devEmpId,
                    'file_employee_name' => $empName,
                    'date' => $parsedDate,
                    'events' => [],
                ];
            }
            if ($grouped[$groupKey]['file_employee_name'] === '' && $empName !== '') {
                $grouped[$groupKey]['file_employee_name'] = $empName;
            }
            $grouped[$groupKey]['events'][] = [
                'row_num' => $rowNum,
                'time' => $parsedTime,
                'state' => $stateType,
            ];
        }

        $normalized = [];
        $idx = 1;
        foreach ($grouped as $g) {
            usort($g['events'], fn ($a, $b) => strcmp($a['time'], $b['time']));
            $rowNums = array_map(fn ($e) => $e['row_num'], $g['events']);

            $explicitIns = array_values(array_filter($g['events'], fn ($e) => $e['state'] === 'in'));
            $explicitOuts = array_values(array_filter($g['events'], fn ($e) => $e['state'] === 'out'));

            $inTime = null;
            $outTime = null;
            $punches = [];

            if (!empty($explicitIns) || !empty($explicitOuts)) {
                $inTime = !empty($explicitIns) ? $explicitIns[0]['time'] : null;
                $outTime = !empty($explicitOuts) ? end($explicitOuts)['time'] : null;
                foreach ($g['events'] as $e) {
                    $punches[] = [
                        'time' => $e['time'],
                        'type' => $e['state'] ?: ($e['time'] === $inTime ? 'in' : 'out'),
                    ];
                }
            } else {
                $inTime = $g['events'][0]['time'];
                if (count($g['events']) > 1) {
                    $lastTime = end($g['events'])['time'];
                    if ($lastTime !== $inTime) {
                        $outTime = $lastTime;
                    }
                }
                foreach ($g['events'] as $i => $e) {
                    $punches[] = [
                        'time' => $e['time'],
                        'type' => $i === 0 ? 'in' : 'out',
                    ];
                }
            }

            $normalized[] = [
                'row_key' => 'grp_' . $idx++,
                'source_row_numbers' => $rowNums,
                'device_code' => $g['device_code'],
                'device_employee_id' => $g['device_employee_id'],
                'file_employee_name' => $g['file_employee_name'],
                'date' => $g['date'],
                'in_time' => $inTime,
                'out_time' => $outTime,
                'punches' => $punches,
                'pre_status' => null,
                'pre_error' => null,
            ];
        }

        return [
            'mode' => 'punch_log',
            'columns' => $colMap,
            'rows' => array_merge($normalized, $extraRows),
        ];
    }

    /**
     * Evaluate normalized rows against active EmployeeDeviceMappings & existing AttendanceRecords/Punches.
     */
    public function evaluateNormalizedRows(
        array $normalizedRows,
        string $defaultDeviceCode,
        string $duplicateStrategy = 'skip',
        ?string $fileHash = null,
        ?int $excludeBatchId = null
    ): array {
        $mappings = EmployeeDeviceMapping::with(['employee.user', 'employee.firm', 'employee.shift', 'employee.policy'])
            ->where('is_active', true)
            ->whereHas('employee', fn ($eq) => $eq->attendanceEligible())
            ->get();

        $mappingLookup = [];
        $numericTrimmedLookup = [];
        $allMappingsByDeviceEmpId = [];

        foreach ($mappings as $m) {
            if ($m->employee) {
                $devUpper = strtoupper($m->device_code);
                $cleanId = $this->normalizeDeviceEmployeeId($m->device_employee_id);
                $lowerId = mb_strtolower($cleanId);
                $mappingLookup[$devUpper . '::' . $lowerId] = $m;

                if (ctype_digit($cleanId)) {
                    $stripped = ltrim($cleanId, '0') ?: '0';
                    $numericTrimmedLookup[$devUpper . '::' . $stripped] = $m;
                }

                $allMappingsByDeviceEmpId[$lowerId][] = $m;
            }
        }

        $previousUpload = null;
        if ($fileHash) {
            $prevQuery = AttendanceImportBatch::with('uploader:id,name')
                ->where('file_hash', $fileHash)
                ->whereIn('status', ['completed', 'partial']);
            if ($excludeBatchId) {
                $prevQuery->where('id', '!=', $excludeBatchId);
            }
            $prev = $prevQuery->latest('id')->first();
            if ($prev) {
                $previousUpload = [
                    'batch_code' => $prev->batch_code,
                    'file_name' => $prev->file_name,
                    'committed_at' => $prev->committed_at?->toDateTimeString(),
                    'uploaded_by' => $prev->uploader?->name,
                    'imported_rows' => $prev->imported_rows,
                ];
            }
        }

        $evaluatedRows = [];
        $unmatchedDeviceIds = [];
        $summary = [
            'total_rows' => count($normalizedRows),
            'valid_rows' => 0,
            'unmatched_rows' => 0,
            'duplicate_rows' => 0,
            'invalid_rows' => 0,
        ];

        foreach ($normalizedRows as $item) {
            $devCode = $this->normalizeDeviceCode($item['device_code'] ?? $defaultDeviceCode);
            $devEmpId = $this->normalizeDeviceEmployeeId((string) ($item['device_employee_id'] ?? ''));
            $lowerId = mb_strtolower($devEmpId);
            $mapKey = $devCode . '::' . $lowerId;
            $mapping = $devEmpId !== '' ? ($mappingLookup[$mapKey] ?? null) : null;

            if (!$mapping && $devEmpId !== '' && ctype_digit($devEmpId)) {
                $stripped = ltrim($devEmpId, '0') ?: '0';
                $mapping = $numericTrimmedLookup[$devCode . '::' . $stripped] ?? null;
            }
            if (!$mapping && $devCode === 'DEFAULT' && $devEmpId !== '' && isset($allMappingsByDeviceEmpId[$lowerId]) && count($allMappingsByDeviceEmpId[$lowerId]) === 1) {
                $mapping = $allMappingsByDeviceEmpId[$lowerId][0];
            }

            $emp = $mapping?->employee;

            $rowResult = [
                'row_key' => $item['row_key'],
                'source_row_numbers' => $item['source_row_numbers'] ?? [],
                'device_code' => $mapping ? strtoupper($mapping->device_code) : $devCode,
                'device_employee_id' => $devEmpId,
                'file_employee_name' => $item['file_employee_name'] ?? '',
                'crm_employee_id' => $emp?->id,
                'crm_emp_code' => $emp?->emp_code,
                'crm_employee_name' => $emp?->name,
                'crm_department' => $emp?->department,
                'date' => $item['date'] ?? null,
                'in_time' => $item['in_time'] ?? null,
                'out_time' => $item['out_time'] ?? null,
                'report_status' => $item['report_status'] ?? null,
                'punches' => $item['punches'] ?? [],
                'status' => 'valid',
                'error' => null,
            ];

            if (!empty($item['pre_status'])) {
                $rowResult['status'] = $item['pre_status'];
                $rowResult['error'] = $item['pre_error'] ?? 'Invalid row.';
                if ($item['pre_status'] === 'duplicate_in_file') {
                    $summary['duplicate_rows']++;
                } else {
                    $summary['invalid_rows']++;
                }
                $evaluatedRows[] = $rowResult;
                continue;
            }

            if (!$mapping || !$emp) {
                $rowResult['status'] = 'unmatched';
                $rowResult['error'] = "Unmapped ZKT Device Employee ID '{$devEmpId}' on device '{$devCode}'.";
                $summary['unmatched_rows']++;
                $unmatchedDeviceIds[$devCode . '::' . $devEmpId] = [
                    'device_code' => $devCode,
                    'device_employee_id' => $devEmpId,
                    'file_employee_name' => $item['file_employee_name'] ?? '',
                ];
                $evaluatedRows[] = $rowResult;
                continue;
            }

            if ($emp->isAttendanceExempt()) {
                $rowResult['status'] = 'invalid';
                $rowResult['error'] = "Super Admin account {$emp->name} ({$emp->emp_code}) is exempt from attendance tracking.";
                $summary['invalid_rows']++;
                $evaluatedRows[] = $rowResult;
                continue;
            }

            if ($emp->user && !$emp->user->is_active) {
                $rowResult['status'] = 'invalid';
                $rowResult['error'] = "Mapped CRM employee {$emp->name} ({$emp->emp_code}) is inactive.";
                $summary['invalid_rows']++;
                $evaluatedRows[] = $rowResult;
                continue;
            }

            // Check duplicate attendance on same (employee_id, date)
            $dateStr = $rowResult['date'];
            $existingRec = AttendanceRecord::where('employee_id', $emp->id)
                ->where('date', $dateStr)
                ->first();

            $hasExistingAttendance = $this->hasRecordedAttendance($emp->id, $dateStr, $existingRec);
            if ($hasExistingAttendance && $duplicateStrategy === 'skip') {
                $existingIn = $existingRec?->punch_in ?: '—';
                $existingOut = $existingRec?->punch_out ?: '—';
                $rowResult['status'] = 'duplicate_existing';
                $rowResult['error'] = "Attendance already recorded for {$emp->emp_code} on {$dateStr} (In: {$existingIn}, Out: {$existingOut}).";
                $summary['duplicate_rows']++;
                $evaluatedRows[] = $rowResult;
                continue;
            }

            $summary['valid_rows']++;
            $evaluatedRows[] = $rowResult;
        }

        return [
            'summary' => $summary,
            'rows' => $evaluatedRows,
            'unmatched_device_ids' => array_values($unmatchedDeviceIds),
            'previous_upload' => $previousUpload,
        ];
    }

    protected function hasRecordedAttendance(int $employeeId, string $dateStr, ?AttendanceRecord $existingRec = null): bool
    {
        if ($existingRec === null) {
            $existingRec = AttendanceRecord::where('employee_id', $employeeId)
                ->where('date', $dateStr)
                ->first();
        }

        if ($existingRec && ($existingRec->punch_in !== null || $existingRec->punch_out !== null || $existingRec->manual_override || ($existingRec->source === 'ZKT Excel' && $existingRec->is_on_leave))) {
            return true;
        }

        return AttendancePunch::where('employee_id', $employeeId)
            ->whereDate('punch_time', $dateStr)
            ->exists();
    }

    protected function buildExternalPunchKey(string $deviceCode, int $employeeId, string $punchDateTime, string $type): string
    {
        return sha1(strtoupper($deviceCode) . "|{$employeeId}|{$punchDateTime}|{$type}");
    }

    protected function locateHeaderRow(array $rawRows): array
    {
        $limit = min(15, count($rawRows));
        $bestIdx = 0;
        $bestScore = -1;
        $bestCols = [];

        for ($i = 0; $i < $limit; $i++) {
            $cols = $this->mapHeaderRow($rawRows[$i]);
            $score = count($cols);
            if (isset($cols['device_employee_id'])) {
                $score += 3;
            }
            if (isset($cols['date']) || isset($cols['datetime'])) {
                $score += 2;
            }
            if (isset($cols['in_time']) || isset($cols['out_time'])) {
                $score += 2;
            }
            if ($score > $bestScore) {
                $bestScore = $score;
                $bestIdx = $i;
                $bestCols = $cols;
            }
        }

        return ['row_index' => $bestIdx, 'columns' => $bestCols];
    }

    protected function mapHeaderRow(array $row): array
    {
        $aliases = [
            'device_employee_id' => [
                'acno', 'acno.', 'ac_no', 'enrollno', 'enrolno', 'enrollnumber', 'enrolnumber',
                'deviceemployeeid', 'deviceempid', 'deviceuserid', 'zktid', 'zkid', 'biometricid',
                'userid', 'badgenumber', 'pin', 'empid', 'employeeid', 'empno', 'employeeno',
                'idno', 'id', 'no',
            ],
            'employee_name' => ['name', 'employeename', 'empname', 'firstname', 'employeefirstname', 'username', 'fullname', 'staffname'],
            'device_code' => ['devicecode', 'deviceid', 'device', 'terminal', 'machine', 'machineno', 'sn', 'serialno'],
            'date' => ['date', 'attdate', 'attendancedate', 'workdate', 'punchdate', 'logdate', 'dutydate'],
            'in_time' => ['firstpunch', 'firstpunchin', 'clockin', 'intime', 'checkin', 'punchin', 'firstin', 'starttime', 'timein', 'in', 'signin'],
            'out_time' => ['lastpunch', 'lastpunchout', 'clockout', 'outtime', 'checkout', 'punchout', 'lastout', 'endtime', 'timeout', 'out', 'signout'],
            'datetime' => ['datetime', 'punchtime', 'checktime', 'timestamp', 'logtime', 'attdatetime', 'time'],
            'punch_state' => ['state', 'c/in&out', 'cinout', 'punchstate', 'checktype', 'iomode', 'direction', 'status', 'type'],
        ];

        $map = [];
        $priorityMatched = [];

        foreach ($row as $colIdx => $headerRaw) {
            $norm = preg_replace('/[^a-z0-9]+/', '', strtolower(trim((string) $headerRaw)));
            if ($norm === '') {
                continue;
            }

            foreach ($aliases as $canonical => $candidates) {
                $pos = array_search($norm, $candidates, true);
                if ($pos !== false) {
                    if (!isset($map[$canonical]) || $pos < $priorityMatched[$canonical]) {
                        $map[$canonical] = $colIdx;
                        $priorityMatched[$canonical] = $pos;
                    }
                    break;
                }
            }
        }

        return $map;
    }

    public function parseDateValue(mixed $val): ?string
    {
        $str = trim((string) $val);
        if ($str === '' || in_array(strtolower($str), ['-', '--', 'n/a', 'null'], true)) {
            return null;
        }

        // Excel serial date (between 1980 and 2100 -> roughly 29221..73050)
        if (is_numeric($str)) {
            $num = (float) $str;
            if ($num >= 20000 && $num <= 80000) {
                $days = (int) floor($num);
                return Carbon::create(1899, 12, 30, 0, 0, 0)->addDays($days)->format('Y-m-d');
            }
            return null;
        }

        // Exact formats commonly exported by ZKTeco / Excel
        $formats = [
            'Y-m-d',
            'Y-m-d H:i:s',
            'Y-m-d H:i',
            'd/m/Y',
            'd/m/Y H:i:s',
            'd/m/Y H:i',
            'd-m-Y',
            'd-m-Y H:i:s',
            'd-m-Y H:i',
            'd-M-Y',
            'd M Y',
            'Y/m/d',
            'm/d/Y',
            'm/d/Y H:i:s',
            'm/d/Y H:i',
        ];

        foreach ($formats as $fmt) {
            try {
                $dt = Carbon::createFromFormat('!' . $fmt, $str);
                if ($dt && $dt->year >= 2000 && $dt->year <= 2100) {
                    return $dt->format('Y-m-d');
                }
            } catch (\Throwable $e) {
                // try next format
            }
        }

        try {
            $dt = Carbon::parse($str);
            if ($dt->year >= 2000 && $dt->year <= 2100) {
                return $dt->format('Y-m-d');
            }
        } catch (\Throwable $e) {
            return null;
        }

        return null;
    }

    public function parseTimeValue(mixed $val): ?string
    {
        $str = trim((string) $val);
        if ($str === '' || in_array(strtolower($str), ['-', '--', 'n/a', 'null', 'absent'], true)) {
            return null;
        }

        // Excel fractional time (0 <= val < 1) or Excel datetime serial (> 20000 with fractional part)
        if (is_numeric($str)) {
            $num = (float) $str;
            if ($num >= 0.0 && $num < 1.0) {
                $seconds = (int) round($num * 86400);
                if ($seconds >= 86400) {
                    $seconds = 86399;
                }
                return sprintf('%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60));
            }
            if ($num >= 20000 && $num <= 80000) {
                $fraction = $num - floor($num);
                if ($fraction > 0) {
                    $seconds = (int) round($fraction * 86400);
                    return sprintf('%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60));
                }
            }
            return null;
        }

        // Date-only strings shouldn't be mistaken for time
        if (preg_match('/^\d{4}[-\/]\d{1,2}[-\/]\d{1,2}$/', $str) || preg_match('/^\d{1,2}[-\/]\d{1,2}[-\/]\d{2,4}$/', $str)) {
            return null;
        }

        // Datetime string: extract time component
        if (preg_match('/(\d{1,2}:\d{2}(?::\d{2})?(?:\s*[AP]M)?)$/i', $str, $m)) {
            $str = trim($m[1]);
        }

        foreach (['H:i', 'H:i:s', 'G:i', 'G:i:s', 'h:i A', 'h:i:s A', 'g:i A', 'g:i:s A'] as $fmt) {
            try {
                $dt = Carbon::createFromFormat($fmt, strtoupper($str));
                if ($dt) {
                    return $dt->format('H:i');
                }
            } catch (\Throwable $e) {
                // continue
            }
        }

        return null;
    }

    protected function parsePunchState(string $state): ?string
    {
        $clean = strtolower(trim($state));
        if ($clean === '') {
            return null;
        }
        if (in_array($clean, ['0', 'in', 'c/in', 'check in', 'checkin', 'i', 'clock in', 'punch in'], true)) {
            return 'in';
        }
        if (in_array($clean, ['1', 'out', 'c/out', 'check out', 'checkout', 'o', 'clock out', 'punch out', 'break out'], true)) {
            return 'out';
        }
        if (str_contains($clean, 'in') && !str_contains($clean, 'out')) {
            return 'in';
        }
        if (str_contains($clean, 'out') && !str_contains($clean, 'in')) {
            return 'out';
        }
        return null;
    }

    protected function normalizeDeviceEmployeeId(string $id): string
    {
        $clean = trim($id);
        if ($clean !== '' && preg_match('/^\d+\.0+$/', $clean)) {
            $clean = substr($clean, 0, strpos($clean, '.'));
        }
        return $clean;
    }

    protected function parseStatusMarker(string $rawIn, string $rawOut): ?string
    {
        $candidates = [strtoupper(trim($rawIn)), strtoupper(trim($rawOut))];
        foreach ($candidates as $c) {
            if ($c === '') {
                continue;
            }
            if (in_array($c, ['LEAVE', 'ON LEAVE', 'SL', 'CL', 'PL', 'EL'], true)) {
                return 'On leave';
            }
            if (in_array($c, ['ABSENT', 'AB'], true)) {
                return 'Absent';
            }
            if (in_array($c, ['HOLIDAY', 'HOL'], true)) {
                return 'Holiday';
            }
            if (in_array($c, ['WO', 'WEEKLY OFF', 'WEEK OFF', 'OFF'], true)) {
                return 'Weekly off';
            }
        }
        return null;
    }

    protected function detectReportDate(array $rawRows, string $filename): ?string
    {
        // Check top banner rows like "From  November 26 2026  To  November 26 2026"
        $limit = min(6, count($rawRows));
        for ($i = 0; $i < $limit; $i++) {
            $line = trim(implode(' ', array_filter($rawRows[$i], fn ($v) => trim((string) $v) !== '')));
            if ($line === '') {
                continue;
            }
            if (preg_match('/(?:From|Date)\s*:?\s*([A-Za-z]+\s+\d{1,2},?\s+\d{4}|\d{1,2}[-\/]\d{1,2}[-\/]\d{4}|\d{4}[-\/]\d{1,2}[-\/]\d{1,2})/i', $line, $m)) {
                $d = $this->parseDateValue($m[1]);
                if ($d) {
                    return $d;
                }
            }
        }

        // Check filename e.g. Aazovo_First_Last_Report_26-11-2026.xlsx or 2026-11-26
        if (preg_match('/(\d{4}[-\/]\d{2}[-\/]\d{2})/', $filename, $m)) {
            return $this->parseDateValue($m[1]);
        }
        if (preg_match('/(\d{2}[-\/]\d{2}[-\/]\d{4})/', $filename, $m)) {
            return $this->parseDateValue($m[1]);
        }

        return null;
    }
}
