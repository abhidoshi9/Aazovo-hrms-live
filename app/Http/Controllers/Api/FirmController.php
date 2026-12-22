<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DocumentTemplate;
use App\Models\Firm;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class FirmController extends Controller
{
    protected AuditService $auditService;

    public function __construct(AuditService $auditService)
    {
        $this->auditService = $auditService;
    }

    public function index(): JsonResponse
    {
        $firms = Firm::withCount('employees')->orderBy('name')->get();
        return response()->json([
            'status' => 'success',
            'firms' => $firms,
            'data' => $firms,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user || !$user->canManageHr()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized. Admin or HR access required.'], 403);
        }

        $request->validate([
            'name' => 'required|string|max:120|unique:firms,name',
            'code' => 'nullable|string|max:30|unique:firms,code',
            'location' => 'nullable|string|max:150',
        ]);

        $code = trim((string) $request->input('code', ''));
        if ($code === '') {
            $initials = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', implode('', array_map(fn($w) => substr($w, 0, 1), preg_split('/\s+/', trim($request->name))))));
            $code = ($initials ?: 'FIRM') . '-' . (Firm::count() + 1);
            while (Firm::where('code', $code)->exists()) {
                $code = ($initials ?: 'FIRM') . '-' . random_int(100, 999);
            }
        }

        $firm = Firm::create([
            'name' => trim($request->name),
            'code' => strtoupper($code),
            'location' => trim((string) $request->input('location', 'Head Office')) ?: 'Head Office',
        ]);

        DocumentTemplate::ensureLetterheadTemplatesForFirm($firm->name);

        $this->auditService->log(
            'Firm Created',
            'Firms',
            "Created company/firm '{$firm->name}' ({$firm->code}).",
            $user,
            null,
            $firm->toArray(),
            $request->ip()
        );

        return response()->json([
            'status' => 'success',
            'message' => "Firm '{$firm->name}' created successfully.",
            'data' => $firm,
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        if (!$user || !$user->canManageHr()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized. Admin or HR access required.'], 403);
        }

        $firm = Firm::findOrFail($id);
        $before = $firm->toArray();
        $oldName = $firm->name;

        $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('firms', 'name')->ignore($firm->id)],
            'code' => ['required', 'string', 'max:30', Rule::unique('firms', 'code')->ignore($firm->id)],
            'location' => 'nullable|string|max:150',
        ]);

        $firm->update([
            'name' => trim($request->name),
            'code' => strtoupper(trim($request->code)),
            'location' => trim((string) $request->input('location', $firm->location)),
        ]);

        if ($oldName !== $firm->name) {
            DocumentTemplate::where('applies_to', $oldName)->update(['applies_to' => $firm->name]);
        }

        $this->auditService->log(
            'Firm Updated',
            'Firms',
            "Updated firm '{$firm->name}' ({$firm->code}).",
            $user,
            $before,
            $firm->toArray(),
            $request->ip()
        );

        return response()->json([
            'status' => 'success',
            'message' => "Firm '{$firm->name}' updated.",
            'data' => $firm,
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        if (!$user || !$user->isAdmin()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized. Restricted to Administrators.'], 403);
        }

        $firm = Firm::withCount('employees')->findOrFail($id);
        if ($firm->employees_count > 0) {
            return response()->json([
                'status' => 'error',
                'message' => "Cannot delete '{$firm->name}' while {$firm->employees_count} employee(s) are assigned to it.",
            ], 422);
        }

        $before = $firm->toArray();
        $name = $firm->name;
        $firm->delete();

        $this->auditService->log(
            'Firm Deleted',
            'Firms',
            "Deleted firm '{$name}'.",
            $user,
            $before,
            null,
            $request->ip()
        );

        return response()->json([
            'status' => 'success',
            'message' => "Firm '{$name}' deleted.",
        ]);
    }
}
