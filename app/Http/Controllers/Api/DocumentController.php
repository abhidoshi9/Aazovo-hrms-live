<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DocumentTemplate;
use App\Models\Employee;
use App\Models\Firm;
use App\Models\GeneratedDocument;
use App\Services\AuditService;
use App\Services\DocumentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DocumentController extends Controller
{
    protected DocumentService $documentService;
    protected AuditService $auditService;

    public function __construct(DocumentService $documentService, AuditService $auditService)
    {
        $this->documentService = $documentService;
        $this->auditService = $auditService;
    }

    public function templates(Request $request): JsonResponse
    {
        $user = $request->user();
        $requestedFirm = $request->query('firm', 'all');

        DocumentTemplate::ensureSharedLetterheadTemplates();

        $tplQuery = DocumentTemplate::query();
        $empQuery = Employee::active()->with('firm');
        $firmQuery = Firm::orderBy('name');

        $assignedFirm = $user?->employee?->firm;

        if ($user && !$user->isSuperAdmin()) {
            if (!$assignedFirm) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Unauthorized: no firm is assigned to your account.',
                ], 403);
            }
            // Non-Super-Admin with an assigned firm can ONLY access their assigned firm
            $firmFilter = $assignedFirm->name;
            $tplQuery->whereIn('applies_to', ['all', $firmFilter]);
            if (DocumentTemplate::where('applies_to', $firmFilter)->where('code', 'like', 'tpl-lh-%')->exists()) {
                $tplQuery->whereNotIn('code', ['tpl-lh-salary-slip', 'tpl-lh-offer-letter', 'tpl-lh-experience-letter']);
            }
            $empQuery->where('firm_id', $assignedFirm->id);
            if ($user->isEmployee()) {
                $empQuery->where('id', $user->employee->id);
            }
            $firmQuery->where('id', $assignedFirm->id);
        } else {
            // Super Admin only: unrestricted cross-firm listing
            $firmFilter = $requestedFirm ?: 'all';
            if ($firmFilter !== 'all') {
                $firmRecord = Firm::where('name', $firmFilter)->first();
                if ($firmRecord) {
                    $tplQuery->whereIn('applies_to', ['all', $firmRecord->name]);
                    if (DocumentTemplate::where('applies_to', $firmRecord->name)->where('code', 'like', 'tpl-lh-%')->exists()) {
                        $tplQuery->whereNotIn('code', ['tpl-lh-salary-slip', 'tpl-lh-offer-letter', 'tpl-lh-experience-letter']);
                    }
                    $empQuery->where('firm_id', $firmRecord->id);
                } else {
                    $tplQuery->whereRaw('1 = 0');
                    $empQuery->whereRaw('1 = 0');
                }
            }
        }

        $templates = $tplQuery->orderBy('id')->get();
        $employees = $empQuery->orderBy('emp_code')->get(['id', 'emp_code', 'name', 'designation', 'department', 'firm_id', 'salary', 'joining_date']);
        $firms = $firmQuery->get(['id', 'name', 'code', 'location']);

        return response()->json([
            'status' => 'success',
            'firm' => $firmFilter,
            'templates' => $templates,
            'employees' => $employees,
            'firms' => $firms,
        ]);
    }

    public function saveTemplate(Request $request, $id = null): JsonResponse
    {
        $user = $request->user();
        if (!$user || !$user->canManageHr()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized. Only Super Admin, Admin, or HR can manage document templates.'], 403);
        }

        $request->validate([
            'name' => 'required|string',
            'type' => 'required|string',
            'body' => 'required|string',
            'applies_to' => 'nullable|string',
        ]);

        $appliesTo = $request->input('applies_to', 'all');
        if (!$user->isSuperAdmin()) {
            $assignedFirm = $user->employee?->firm;
            if (!$assignedFirm) {
                return response()->json(['status' => 'error', 'message' => 'Unauthorized: no firm is assigned to your account.'], 403);
            }
            if ($appliesTo && $appliesTo !== 'all' && $appliesTo !== $assignedFirm->name) {
                return response()->json(['status' => 'error', 'message' => 'Unauthorized: cannot create or modify templates for another firm.'], 403);
            }
            $appliesTo = $assignedFirm->name;
        }

        if ($id) {
            $tpl = DocumentTemplate::findOrFail($id);
            if (!$user->isSuperAdmin() && $tpl->applies_to !== $user->employee?->firm?->name) {
                return response()->json(['status' => 'error', 'message' => 'Unauthorized: cannot modify templates outside your assigned firm.'], 403);
            }
            $before = $tpl->toArray();
            $tpl->update([
                'name' => $request->name,
                'type' => $request->type,
                'body' => $request->body,
                'applies_to' => $appliesTo,
            ]);

            $this->auditService->log(
                'Template Updated',
                'Documents',
                "Updated document template '{$tpl->name}'.",
                $user,
                $before,
                $tpl->toArray(),
                $request->ip()
            );

            return response()->json(['status' => 'success', 'message' => 'Template updated.', 'data' => $tpl]);
        }

        $code = 'tpl-' . strtolower(substr(preg_replace('/[^a-zA-Z0-9]/', '', $request->name), 0, 8)) . '-' . rand(10, 99);
        $tpl = DocumentTemplate::create([
            'code' => $code,
            'name' => $request->name,
            'type' => $request->type,
            'body' => $request->body,
            'applies_to' => $appliesTo,
        ]);

        $this->auditService->log(
            'Template Created',
            'Documents',
            "Created document template '{$tpl->name}'.",
            $user,
            null,
            $tpl->toArray(),
            $request->ip()
        );

        return response()->json(['status' => 'success', 'message' => 'Template created.', 'data' => $tpl], 201);
    }

    public function deleteTemplate(Request $request, $id): JsonResponse
    {
        $user = $request->user();
        if (!$user || !$user->canManageHr()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized. Only Super Admin, Admin, or HR can delete document templates.'], 403);
        }

        $tpl = DocumentTemplate::withCount('generatedDocuments')->findOrFail($id);
        if (!$user->isSuperAdmin()) {
            $assignedFirm = $user->employee?->firm;
            if (!$assignedFirm || $tpl->applies_to !== $assignedFirm->name) {
                return response()->json(['status' => 'error', 'message' => 'Unauthorized: cannot delete templates outside your assigned firm.'], 403);
            }
        }
        if ($tpl->generated_documents_count > 0) {
            return response()->json(['status' => 'error', 'message' => 'Cannot delete template with existing generated documents.'], 422);
        }

        $name = $tpl->name;
        $before = $tpl->toArray();
        $tpl->delete();

        $this->auditService->log(
            'Template Deleted',
            'Documents',
            "Deleted document template '{$name}'.",
            $user,
            $before,
            null,
            $request->ip()
        );

        return response()->json(['status' => 'success', 'message' => 'Template deleted.']);
    }

    public function generate(Request $request): JsonResponse
    {
        $request->validate([
            'template_id' => 'required|exists:document_templates,id',
            'employee_id' => 'required|exists:employees,id',
            'month' => 'required|string',
            'save' => 'nullable|boolean',
            'firm' => 'nullable|string',
        ]);

        $user = $request->user();
        $emp = Employee::with('firm')->findOrFail($request->employee_id);

        // RBAC: If employee, submitted employee_id MUST exactly match their linked employee ID
        if ($user->isEmployee() && (!$user->employee || (int) $user->employee->id !== (int) $emp->id)) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized: employees can only generate documents for their own profile.'], 403);
        }

        $template = DocumentTemplate::findOrFail($request->template_id);
        $additional = [];
        $requestedFirm = $request->input('firm');
        $empFirmName = $emp->firm?->name;

        if ($user->isEmployee()) {
            if (!$empFirmName) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Unauthorized: no firm assigned to your employee profile.',
                ], 403);
            }
            if ($requestedFirm && $requestedFirm !== 'all' && $requestedFirm !== $empFirmName) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Unauthorized: requested company is outside your permitted firm scope.',
                ], 403);
            }
            if ($template->applies_to && $template->applies_to !== 'all' && $template->applies_to !== $empFirmName) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Unauthorized: template is outside your permitted firm scope.',
                ], 403);
            }
            $additional['active_firm'] = $empFirmName;
        } elseif (!$user->isSuperAdmin()) {
            $assignedFirm = $user->employee?->firm;
            if (!$assignedFirm) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Unauthorized: no firm is assigned to your account.',
                ], 403);
            }
            if ((int) $emp->firm_id !== (int) $assignedFirm->id) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Unauthorized: selected employee does not belong to your permitted firm.',
                ], 403);
            }
            if ($requestedFirm && $requestedFirm !== 'all' && $requestedFirm !== $assignedFirm->name) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Unauthorized: you are not permitted to access another company.',
                ], 403);
            }
            if ($template->applies_to && $template->applies_to !== 'all' && $template->applies_to !== $assignedFirm->name) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Unauthorized: template belongs to another company.',
                ], 403);
            }
            $additional['active_firm'] = $assignedFirm->name;
        } else {
            // Super Admin: may select any existing firm, provided the selected employee belongs to it
            if ($requestedFirm && $requestedFirm !== 'all') {
                $firmRecord = Firm::where('name', $requestedFirm)->first();
                if (!$firmRecord) {
                    return response()->json([
                        'status' => 'error',
                        'message' => "Invalid company/firm '{$requestedFirm}'.",
                    ], 422);
                }
                if ($emp->firm_id !== $firmRecord->id) {
                    return response()->json([
                        'status' => 'error',
                        'message' => "Selected employee '{$emp->name}' belongs to '{$empFirmName}' and does not belong to '{$firmRecord->name}'.",
                    ], 422);
                }
                if ($template->applies_to && $template->applies_to !== 'all' && $template->applies_to !== $firmRecord->name) {
                    return response()->json([
                        'status' => 'error',
                        'message' => "Template '{$template->name}' belongs to '{$template->applies_to}' and cannot be rendered under '{$firmRecord->name}'.",
                    ], 422);
                }
                $additional['active_firm'] = $firmRecord->name;
            } elseif ($template->applies_to && $template->applies_to !== 'all' && $template->applies_to !== $empFirmName) {
                return response()->json([
                    'status' => 'error',
                    'message' => "Template '{$template->name}' belongs to '{$template->applies_to}' and does not match '{$empFirmName}'.",
                ], 422);
            }
        }

        $html = $this->documentService->renderTemplate($template, $emp, $request->month, $additional);

        $savedDoc = null;
        if ($request->boolean('save', true)) {
            $savedDoc = $this->documentService->generateAndSave($template, $emp, $request->month, $user, $additional);
            $this->auditService->log(
                'Document Generated',
                'Documents',
                "Generated '{$template->name}' for {$emp->name} ({$request->month}).",
                $user,
                null,
                ['document_id' => $savedDoc->id],
                $request->ip()
            );
        }

        return response()->json([
            'status' => 'success',
            'rendered_html' => $html,
            'title' => "{$template->name} - {$emp->name} ({$request->month})",
            'document' => $savedDoc,
        ]);
    }

    public function myDocuments(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = GeneratedDocument::with(['template', 'employee.firm'])->orderBy('created_at', 'desc');

        if ($user->isEmployee()) {
            if (!$user->employee) {
                return response()->json(['status' => 'success', 'data' => []]);
            }
            $query->where('employee_id', $user->employee->id);
        }

        $docs = $query->get();

        return response()->json([
            'status' => 'success',
            'data' => $docs,
        ]);
    }
}
