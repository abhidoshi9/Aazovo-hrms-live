<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendanceImportBatch;
use App\Services\AttendanceImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AttendanceImportController extends Controller
{
    protected AttendanceImportService $importService;

    public function __construct(AttendanceImportService $importService)
    {
        $this->importService = $importService;
    }

    protected function authorizeImportAccess($user): ?JsonResponse
    {
        if (!$user || $user->isEmployee()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized: Only administrators and HR managers can import attendance files.',
            ], 403);
        }
        return null;
    }

    public function index(Request $request): JsonResponse
    {
        if ($err = $this->authorizeImportAccess($request->user())) {
            return $err;
        }

        $batches = AttendanceImportBatch::with('uploader:id,name,email')
            ->select([
                'id',
                'batch_code',
                'source_channel',
                'device_code',
                'file_name',
                'file_hash',
                'duplicate_strategy',
                'status',
                'total_rows',
                'valid_rows',
                'imported_rows',
                'skipped_duplicates',
                'unmatched_rows',
                'invalid_rows',
                'error_summary',
                'uploaded_by',
                'committed_at',
                'created_at',
            ])
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        return response()->json([
            'status' => 'success',
            'success' => true,
            'data' => $batches,
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        if ($err = $this->authorizeImportAccess($request->user())) {
            return $err;
        }

        $batch = AttendanceImportBatch::with('uploader:id,name,email')->findOrFail($id);

        return response()->json([
            'status' => 'success',
            'success' => true,
            'data' => $batch,
        ]);
    }

    public function preview(Request $request): JsonResponse
    {
        $authUser = $request->user();
        if ($err = $this->authorizeImportAccess($authUser)) {
            return $err;
        }

        $request->validate([
            'file' => 'required|file|max:10240',
            'device_code' => 'nullable|string|max:100',
            'duplicate_strategy' => 'nullable|in:skip,overwrite',
            'report_date' => 'nullable|date',
            'force_report_date' => 'nullable|boolean',
        ]);

        try {
            $batch = $this->importService->previewExcelUpload(
                $request->file('file'),
                $authUser,
                (string) $request->input('device_code', 'DEFAULT'),
                (string) $request->input('duplicate_strategy', 'skip'),
                $request->ip(),
                $request->input('report_date'),
                $request->boolean('force_report_date', false)
            );

            return response()->json([
                'status' => 'success',
                'success' => true,
                'message' => 'Attendance sheet parsed and validated for preview.',
                'data' => $batch,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function repreview(Request $request, int $id): JsonResponse
    {
        if ($err = $this->authorizeImportAccess($request->user())) {
            return $err;
        }

        $request->validate([
            'duplicate_strategy' => 'nullable|in:skip,overwrite',
        ]);

        $batch = AttendanceImportBatch::findOrFail($id);
        $updated = $this->importService->repreviewBatch($batch, $request->input('duplicate_strategy'));

        return response()->json([
            'status' => 'success',
            'success' => true,
            'message' => 'Preview refreshed with latest employee mappings.',
            'data' => $updated,
        ]);
    }

    public function commit(Request $request, int $id): JsonResponse
    {
        $authUser = $request->user();
        if ($err = $this->authorizeImportAccess($authUser)) {
            return $err;
        }

        $request->validate([
            'duplicate_strategy' => 'nullable|in:skip,overwrite',
            'row_keys' => 'nullable|array',
        ]);

        $batch = AttendanceImportBatch::findOrFail($id);

        try {
            $result = $this->importService->commitBatch(
                $batch,
                $authUser,
                $request->input('duplicate_strategy'),
                $request->input('row_keys'),
                $request->ip()
            );

            return response()->json([
                'status' => 'success',
                'success' => true,
                'message' => "Imported {$result['imported_count']} attendance record(s) into CRM attendance.",
                'data' => $result['batch'],
                'summary' => [
                    'imported_count' => $result['imported_count'],
                    'skipped_duplicates' => $result['skipped_duplicates'],
                    'unmatched_count' => $result['unmatched_count'],
                    'invalid_count' => $result['invalid_count'],
                ],
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        }
    }
}
