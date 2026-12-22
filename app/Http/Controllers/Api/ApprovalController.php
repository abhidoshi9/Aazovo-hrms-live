<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendanceRecord;
use App\Models\AttendanceRegularization;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Services\AttendanceService;
use App\Services\AuditService;
use App\Services\NotificationService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ApprovalController extends Controller
{
    protected AttendanceService $attendanceService;
    protected AuditService $auditService;
    protected NotificationService $notificationService;

    public function __construct(
        AttendanceService $attendanceService,
        AuditService $auditService,
        NotificationService $notificationService
    ) {
        $this->attendanceService = $attendanceService;
        $this->auditService = $auditService;
        $this->notificationService = $notificationService;
    }

    // --- LEAVE REQUESTS ---

    public function leaves(Request $request): JsonResponse
    {
        $user = $request->user();
        $status = $request->query('status', 'all');
        $firm = $request->query('firm', 'all');
        $fromDate = $request->query('from_date');
        $toDate = $request->query('to_date');
        $rawEmpIds = $request->query('employee_ids');
        $selectedEmpIds = is_array($rawEmpIds)
            ? array_values(array_filter(array_map('intval', $rawEmpIds)))
            : (is_string($rawEmpIds) && trim($rawEmpIds) !== '' ? array_values(array_filter(array_map('intval', explode(',', $rawEmpIds)))) : []);

        $query = LeaveRequest::with(['employee.firm', 'employee.shift', 'employee.policy.shift', 'reviewer'])
            ->whereHas('employee', fn ($eq) => $eq->attendanceEligible())
            ->orderBy('created_at', 'desc');

        if ($user->isEmployee()) {
            if (!$user->employee) {
                return response()->json(['status' => 'success', 'data' => []]);
            }
            $query->where('employee_id', $user->employee->id);
        } else {
            if ($firm && $firm !== 'all') {
                $query->whereHas('employee.firm', fn($q) => $q->where('name', $firm));
            }
            if (!empty($selectedEmpIds)) {
                $query->whereIn('employee_id', $selectedEmpIds);
            }
        }

        if ($fromDate) {
            $query->whereDate('to_date', '>=', $fromDate);
        }
        if ($toDate) {
            $query->whereDate('from_date', '<=', $toDate);
        }

        if ($status && $status !== 'all') {
            $query->where('status', $status);
        }

        $leaves = $query->get();

        return response()->json([
            'status' => 'success',
            'data' => $leaves,
        ]);
    }

    public function storeLeave(Request $request): JsonResponse
    {
        $request->validate([
            'from_date' => 'required|date',
            'to_date' => 'required|date|after_or_equal:from_date',
            'half_day' => 'boolean',
            'half_day_type' => 'nullable|string',
            'is_paid' => 'nullable|boolean',
            'paid_leave_reason' => 'required_if:is_paid,true|nullable|string|max:120',
            'reason' => 'required|string',
            'employee_id' => 'nullable|exists:employees,id',
            'attachment' => 'nullable|file|mimes:pdf,jpg,jpeg,png|mimetypes:application/pdf,image/jpeg,image/png|max:5120',
        ]);

        $user = $request->user();
        $employeeId = null;

        if ($user->isEmployee()) {
            if (!$user->employee) {
                return response()->json(['status' => 'error', 'message' => 'No employee profile linked to user.'], 403);
            }
            $employeeId = $user->employee->id;
        } else {
            $employeeId = $request->employee_id ?: (
                !$user->isSuperAdmin() && $user->employee
                    ? $user->employee->id
                    : Employee::attendanceEligible()->first()?->id
            );
        }

        $targetEmp = $employeeId ? Employee::with('user')->find($employeeId) : null;
        if (!$targetEmp || $targetEmp->isAttendanceExempt()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Super Admin users are exempt from attendance and leave tracking.',
            ], 422);
        }

        $code = 'LV-' . (100 + LeaveRequest::count() + 1);

        $isPaid = $request->boolean('is_paid', false);
        $attachmentPath = null;
        if ($request->hasFile('attachment')) {
            $attachmentPath = $this->storePrivateAttachment($request->file('attachment'));
        }

        $leave = LeaveRequest::create([
            'code' => $code,
            'employee_id' => $employeeId,
            'from_date' => $request->from_date,
            'to_date' => $request->to_date,
            'half_day' => (bool) $request->half_day,
            'half_day_type' => $request->half_day_type,
            'is_paid' => $isPaid,
            'paid_leave_reason' => $isPaid ? $request->paid_leave_reason : null,
            'reason' => $request->reason,
            'attachment_path' => $attachmentPath,
            'status' => 'Pending',
            'notified' => false,
        ]);

        $this->auditService->log(
            'Leave Requested',
            'Approvals',
            "Submitted leave request {$code} from {$request->from_date} to {$request->to_date} for {$leave->employee->name}.",
            $user,
            null,
            ['leave' => $leave],
            $request->ip()
        );

        $this->notificationService->notifyHrManagersAndAdmins(
            'leave',
            "New Leave Request ({$code})",
            "{$leave->employee->name} requested leave ({$request->from_date} to {$request->to_date}).",
            '/approvals',
            ['leave_id' => $leave->id, 'employee_id' => $leave->employee_id],
            $targetEmp->firm_id
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Leave request submitted successfully.',
            'data' => $leave->load('employee.firm'),
        ], 201);
    }

    public function approveLeave(Request $request, $id): JsonResponse
    {
        $user = $request->user();
        if ($user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
        }

        $leave = LeaveRequest::with('employee')->findOrFail($id);
        $before = $leave->toArray();

        $leave->status = 'Approved';
        $leave->reviewed_by = $user->id;
        $leave->reviewed_at = now();
        $leave->remarks = $request->input('remarks', 'Approved by administrator');
        $leave->save();

        // Recalculate affected attendance records
        $start = Carbon::parse($leave->from_date);
        $end = Carbon::parse($leave->to_date);
        for ($d = $start->copy(); $d->lte($end); $d->addDay()) {
            $dStr = $d->format('Y-m-d');
            $this->attendanceService->syncAttendanceForDate($dStr);
        }

        $this->auditService->log(
            'Leave Approved',
            'Approvals',
            "Approved leave {$leave->code} for {$leave->employee->name} ({$leave->from_date} to {$leave->to_date}).",
            $user,
            $before,
            $leave->toArray(),
            $request->ip()
        );

        if ($leave->employee?->user) {
            $this->notificationService->notifyUser(
                $leave->employee->user,
                'leave',
                "Leave Approved ({$leave->code})",
                "Your leave from {$leave->from_date} to {$leave->to_date} was approved.",
                '/leaves',
                ['leave_id' => $leave->id, 'status' => 'Approved']
            );
        }

        return response()->json([
            'status' => 'success',
            'message' => "Leave {$leave->code} approved.",
            'data' => $leave,
        ]);
    }

    public function rejectLeave(Request $request, $id): JsonResponse
    {
        $user = $request->user();
        if ($user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
        }

        $leave = LeaveRequest::with('employee')->findOrFail($id);
        $before = $leave->toArray();

        $leave->status = 'Rejected';
        $leave->reviewed_by = $user->id;
        $leave->reviewed_at = now();
        $leave->remarks = $request->input('remarks', 'Rejected by administrator');
        $leave->save();

        // Recalculate affected attendance records if previously approved
        $start = Carbon::parse($leave->from_date);
        $end = Carbon::parse($leave->to_date);
        for ($d = $start->copy(); $d->lte($end); $d->addDay()) {
            $dStr = $d->format('Y-m-d');
            $this->attendanceService->syncAttendanceForDate($dStr);
        }

        $this->auditService->log(
            'Leave Rejected',
            'Approvals',
            "Rejected leave {$leave->code} for {$leave->employee->name}. Reason: {$leave->remarks}",
            $user,
            $before,
            $leave->toArray(),
            $request->ip()
        );

        if ($leave->employee?->user) {
            $this->notificationService->notifyUser(
                $leave->employee->user,
                'leave',
                "Leave Rejected ({$leave->code})",
                "Your leave request {$leave->code} was rejected. Remarks: {$leave->remarks}",
                '/leaves',
                ['leave_id' => $leave->id, 'status' => 'Rejected']
            );
        }

        return response()->json([
            'status' => 'success',
            'message' => "Leave {$leave->code} rejected.",
            'data' => $leave,
        ]);
    }

    public function cancelLeave(Request $request, $id): JsonResponse
    {
        $user = $request->user();
        $leave = LeaveRequest::with('employee.user')->findOrFail($id);

        if ($user->isEmployee() && (!$user->employee || $leave->employee_id !== $user->employee->id)) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
        }

        if ($leave->status !== 'Pending') {
            return response()->json([
                'status' => 'error',
                'message' => 'Only pending leave requests can be cancelled.',
            ], 422);
        }

        $before = $leave->toArray();
        $code = $leave->code;
        $empName = $leave->employee?->name ?? 'Employee';
        $payload = array_merge($before, [
            'status' => 'Cancelled',
            'reviewed_by' => $user->id,
            'reviewed_at' => now()->toIso8601String(),
            'remarks' => $request->input('remarks', 'Cancelled by requester'),
        ]);

        // Delete the unapproved pending record so existing status enum ('Pending'|'Approved'|'Rejected') remains untouched
        $leave->delete();

        $this->auditService->log(
            'Leave Cancelled',
            'Approvals',
            "Cancelled pending leave {$code} for {$empName}.",
            $user,
            $before,
            $payload,
            $request->ip()
        );

        return response()->json([
            'status' => 'success',
            'message' => "Leave {$code} cancelled.",
            'data' => $payload,
        ]);
    }

    public function bulkLeaves(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
        }

        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'exists:leave_requests,id',
            'action' => 'required|in:approve,reject',
            'remarks' => 'nullable|string',
        ]);

        $status = $request->action === 'approve' ? 'Approved' : 'Rejected';
        $remarks = $request->remarks ?: ($status === 'Approved' ? 'Bulk approved' : 'Bulk rejected');

        $leaves = LeaveRequest::whereIn('id', $request->ids)->get();

        foreach ($leaves as $lv) {
            $lv->status = $status;
            $lv->reviewed_by = $user->id;
            $lv->reviewed_at = now();
            $lv->remarks = $remarks;
            $lv->save();

            $start = Carbon::parse($lv->from_date);
            $end = Carbon::parse($lv->to_date);
            for ($d = $start->copy(); $d->lte($end); $d->addDay()) {
                $this->attendanceService->syncAttendanceForDate($d->format('Y-m-d'));
            }
        }

        $this->auditService->log(
            "Bulk Leave {$status}",
            'Approvals',
            "Bulk {$request->action}d " . count($request->ids) . " leave requests.",
            $user,
            null,
            ['count' => count($request->ids), 'action' => $status],
            $request->ip()
        );

        return response()->json([
            'status' => 'success',
            'message' => count($request->ids) . " leave request(s) {$request->action}d successfully.",
        ]);
    }

    // --- ATTENDANCE REGULARIZATION (AR) ---

    public function regularizations(Request $request): JsonResponse
    {
        $user = $request->user();
        $status = $request->query('status', 'all');
        $firm = $request->query('firm', 'all');
        $fromDate = $request->query('from_date');
        $toDate = $request->query('to_date');
        $rawEmpIds = $request->query('employee_ids');
        $selectedEmpIds = is_array($rawEmpIds)
            ? array_values(array_filter(array_map('intval', $rawEmpIds)))
            : (is_string($rawEmpIds) && trim($rawEmpIds) !== '' ? array_values(array_filter(array_map('intval', explode(',', $rawEmpIds)))) : []);

        $query = AttendanceRegularization::with(['employee.firm', 'employee.shift', 'employee.policy', 'reviewer'])
            ->whereHas('employee', fn ($eq) => $eq->attendanceEligible())
            ->orderBy('created_at', 'desc');

        if ($user->isEmployee()) {
            if (!$user->employee) {
                return response()->json(['status' => 'success', 'data' => []]);
            }
            $query->where('employee_id', $user->employee->id);
        } else {
            if ($firm && $firm !== 'all') {
                $query->whereHas('employee.firm', fn($q) => $q->where('name', $firm));
            }
            if (!empty($selectedEmpIds)) {
                $query->whereIn('employee_id', $selectedEmpIds);
            }
        }

        if ($fromDate) {
            $query->whereDate('date', '>=', $fromDate);
        }
        if ($toDate) {
            $query->whereDate('date', '<=', $toDate);
        }

        if ($status && $status !== 'all') {
            $query->where('status', $status);
        }

        $items = $query->get();

        // Preload corresponding attendance records so actual In/Out times and AR minutes are enriched accurately
        $empIds = $items->pluck('employee_id')->unique()->values();
        $dates = $items->map(fn($it) => $it->date instanceof Carbon ? $it->date->format('Y-m-d') : (string) $it->date)->unique()->values();
        $recordsMap = AttendanceRecord::whereIn('employee_id', $empIds)
            ->whereIn('date', $dates)
            ->get()
            ->keyBy(fn($r) => $r->employee_id . '_' . ($r->date instanceof Carbon ? $r->date->format('Y-m-d') : (string) $r->date));

        $items->each(function ($it) use ($recordsMap) {
            $dStr = $it->date instanceof Carbon ? $it->date->format('Y-m-d') : (string) $it->date;
            $rec = $recordsMap->get($it->employee_id . '_' . $dStr);
            $shift = $it->employee ? $this->attendanceService->getEffectiveShift($it->employee) : null;
            $it->shift_name = $shift ? $shift->name : 'General shift';
            $it->shift_time = $shift ? "{$shift->start_time}–{$shift->end_time}" : null;
            $it->actual_in = $rec?->punch_in;
            $it->actual_out = $rec?->punch_out;
            $it->ar_minutes = $this->attendanceService->computeArMinutes($it, $rec);
        });

        return response()->json([
            'status' => 'success',
            'data' => $items,
        ]);
    }

    public function storeRegularization(Request $request): JsonResponse
    {
        $request->validate([
            'date' => 'required|date',
            'type' => 'nullable|string|in:regularization,early_departure,late_arrival,missed_punch,out_time_exception,wfh,business_trip',
            'req_in' => 'nullable|string',
            'req_out' => 'nullable|string',
            'approved_time' => 'nullable|string',
            'reason' => 'required|string',
            'employee_id' => 'nullable|exists:employees,id',
            'attachment' => 'nullable|file|mimes:pdf,jpg,jpeg,png|mimetypes:application/pdf,image/jpeg,image/png|max:5120',
        ]);

        $user = $request->user();
        $employeeId = null;

        if ($user->isEmployee()) {
            if (!$user->employee) {
                return response()->json(['status' => 'error', 'message' => 'No employee profile linked to user.'], 403);
            }
            $employeeId = $user->employee->id;
        } else {
            $employeeId = $request->employee_id ?: (
                !$user->isSuperAdmin() && $user->employee
                    ? $user->employee->id
                    : Employee::attendanceEligible()->first()?->id
            );
        }

        $targetEmp = $employeeId ? Employee::with('user')->find($employeeId) : null;
        if (!$targetEmp || $targetEmp->isAttendanceExempt()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Super Admin users are exempt from attendance and leave tracking.',
            ], 422);
        }

        $type = $request->input('type', 'regularization');
        $code = 'AR-' . (200 + AttendanceRegularization::count() + 1);

        // Preserve recorded In Time if Out Time Exception / forgot punch out omits req_in, and keep Out Time blank if omitted
        $existingRec = AttendanceRecord::where('employee_id', $employeeId)->where('date', $request->date)->first();
        $reqIn = $request->req_in ?: ($type === 'out_time_exception' ? $existingRec?->punch_in : null);
        $reqOut = $request->req_out ?: null;

        $ar = AttendanceRegularization::create([
            'code' => $code,
            'employee_id' => $employeeId,
            'type' => $type,
            'date' => $request->date,
            'req_in' => $reqIn,
            'req_out' => $reqOut,
            'approved_time' => $request->approved_time ?: null,
            'reason' => $request->reason,
            'status' => 'Pending',
        ]);

        $this->auditService->log(
            'AR Requested',
            'Approvals',
            "Submitted {$type} request {$code} for {$ar->employee->name} on {$request->date}.",
            $user,
            null,
            ['ar' => $ar],
            $request->ip()
        );

        $this->notificationService->notifyHrManagersAndAdmins(
            'regularization',
            "New Regularization Request ({$code})",
            "{$ar->employee->name} submitted a {$type} request for {$request->date}.",
            '/approvals',
            ['ar_id' => $ar->id, 'employee_id' => $ar->employee_id],
            $targetEmp->firm_id
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Attendance request submitted successfully.',
            'data' => $ar->load('employee.firm'),
        ], 201);
    }

    public function approveRegularization(Request $request, $id): JsonResponse
    {
        $user = $request->user();
        if ($user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
        }

        $ar = AttendanceRegularization::with('employee')->findOrFail($id);
        $before = $ar->toArray();

        $ar->status = 'Approved';
        $ar->reviewed_by = $user->id;
        $ar->reviewed_at = now();
        $ar->remarks = $request->input('remarks', 'Approved by administrator');
        $ar->save();

        // Recalculate attendance record for affected date with regularized punch times
        $emp = $ar->employee;
        $dateStr = $ar->date instanceof Carbon ? $ar->date->format('Y-m-d') : (string) $ar->date;
        $rec = AttendanceRecord::where('employee_id', $emp->id)->where('date', $dateStr)->first();

        $inTime = $ar->req_in ?: ($rec ? $rec->punch_in : null);
        $outTime = $ar->req_out ?: ($ar->type === 'out_time_exception' ? null : ($rec ? $rec->punch_out : null));

        $eval = $this->attendanceService->evaluateDayStatus($emp, $dateStr, $inTime, $outTime);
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
                'manual_override' => true,
                'status' => $eval['status'],
                'code' => $eval['code'],
                'pill_class' => $eval['pill_class'],
                'source' => 'Web',
                'geo_status' => 'Inside fence',
                'shift_time' => $eval['shift_time'],
                'is_holiday' => $eval['is_holiday'],
                'is_weekly_off' => $eval['is_weekly_off'],
                'is_on_leave' => $eval['is_on_leave'],
                'is_half_day' => $eval['is_half_day'],
                'is_absent' => $eval['is_absent'],
                'is_msp' => $eval['is_msp'],
                'is_present' => $eval['is_present'],
            ]
        );

        $this->auditService->log(
            'AR Approval',
            'Approvals',
            "Approved {$ar->type} for {$emp->name} on {$ar->date}.",
            $user,
            $before,
            $ar->toArray(),
            $request->ip()
        );

        if ($emp?->user) {
            $this->notificationService->notifyUser(
                $emp->user,
                'regularization',
                "Regularization Approved ({$ar->code})",
                "Your {$ar->type} request for {$dateStr} was approved.",
                '/attendance',
                ['ar_id' => $ar->id, 'date' => $dateStr]
            );
        }

        return response()->json([
            'status' => 'success',
            'message' => "Attendance request {$ar->code} approved and attendance updated.",
            'data' => $ar,
        ]);
    }

    public function rejectRegularization(Request $request, $id): JsonResponse
    {
        $user = $request->user();
        if ($user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
        }

        $ar = AttendanceRegularization::with('employee')->findOrFail($id);
        $before = $ar->toArray();

        $ar->status = 'Rejected';
        $ar->reviewed_by = $user->id;
        $ar->reviewed_at = now();
        $ar->remarks = $request->input('remarks', 'Rejected by administrator');
        $ar->save();

        $this->auditService->log(
            'AR Rejected',
            'Approvals',
            "Rejected AR {$ar->code} for {$ar->employee->name}. Reason: {$ar->remarks}",
            $user,
            $before,
            $ar->toArray(),
            $request->ip()
        );

        if ($ar->employee?->user) {
            $this->notificationService->notifyUser(
                $ar->employee->user,
                'regularization',
                "Regularization Rejected ({$ar->code})",
                "Your regularization {$ar->code} was rejected. Remarks: {$ar->remarks}",
                '/attendance',
                ['ar_id' => $ar->id, 'status' => 'Rejected']
            );
        }

        return response()->json([
            'status' => 'success',
            'message' => "Attendance regularization {$ar->code} rejected.",
            'data' => $ar,
        ]);
    }

    public function bulkRegularizations(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
        }

        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'exists:attendance_regularizations,id',
            'action' => 'required|in:approve,reject',
            'remarks' => 'nullable|string',
        ]);

        $status = $request->action === 'approve' ? 'Approved' : 'Rejected';
        $remarks = $request->remarks ?: ($status === 'Approved' ? 'Bulk approved' : 'Bulk rejected');

        $ars = AttendanceRegularization::whereIn('id', $request->ids)->get();

        foreach ($ars as $ar) {
            $ar->status = $status;
            $ar->reviewed_by = $user->id;
            $ar->reviewed_at = now();
            $ar->remarks = $remarks;
            $ar->save();

            if ($status === 'Approved') {
                $emp = $ar->employee;
                $dateStr = $ar->date instanceof Carbon ? $ar->date->format('Y-m-d') : (string) $ar->date;
                $rec = AttendanceRecord::where('employee_id', $emp->id)->where('date', $dateStr)->first();
                $inTime = $ar->req_in ?: ($rec ? $rec->punch_in : null);
                $outTime = $ar->req_out ?: ($ar->type === 'out_time_exception' ? null : ($rec ? $rec->punch_out : null));
                $eval = $this->attendanceService->evaluateDayStatus($emp, $dateStr, $inTime, $outTime);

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
                        'status' => $eval['status'],
                        'code' => $eval['code'],
                        'pill_class' => $eval['pill_class'],
                        'source' => 'Web',
                        'geo_status' => 'Inside fence',
                        'shift_time' => $eval['shift_time'],
                        'is_holiday' => $eval['is_holiday'],
                        'is_weekly_off' => $eval['is_weekly_off'],
                        'is_on_leave' => $eval['is_on_leave'],
                        'is_half_day' => $eval['is_half_day'],
                        'is_absent' => $eval['is_absent'],
                        'is_msp' => $eval['is_msp'],
                        'is_present' => $eval['is_present'],
                    ]
                );
            }
        }

        $this->auditService->log(
            "Bulk AR {$status}",
            'Approvals',
            "Bulk {$request->action}d " . count($request->ids) . " attendance regularization requests.",
            $user,
            null,
            ['count' => count($request->ids), 'action' => $status],
            $request->ip()
        );

        return response()->json([
            'status' => 'success',
            'message' => count($request->ids) . " attendance regularization(s) {$request->action}d successfully.",
        ]);
    }

    // --- SUPER ADMIN DIRECT EXCEPTION APPROVALS ---

    public function adminApproveEarlyDeparture(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
        }

        $request->validate([
            'employee_id' => 'required|exists:employees,id',
            'date' => 'nullable|date_format:Y-m-d',
            'dates' => 'nullable',
            'approved_time' => 'nullable|string', // optional if user forgot to punch out (out_time_exception)
            'type' => 'nullable|in:early_departure,out_time_exception',
            'reason' => 'nullable|string',
        ]);

        $rawDates = $request->filled('date')
            ? [$request->input('date')]
            : (is_array($request->dates)
                ? array_values(array_filter(array_map('trim', $request->dates)))
                : array_values(array_filter(array_map('trim', explode(',', (string) $request->input('dates', ''))))));

        if (count($rawDates) !== 1 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawDates[0])) {
            return response()->json([
                'status' => 'error',
                'message' => 'Direct exception approval can only be added for a single valid date (YYYY-MM-DD).',
            ], 422);
        }

        $emp = Employee::findOrFail($request->employee_id);
        $dates = [$rawDates[0]];
        $type = $request->input('type', 'early_departure');
        $createdList = [];

        foreach ($dates as $dateStr) {
            $prefix = $type === 'out_time_exception' ? 'OT-' : 'ED-';
            $code = $prefix . (300 + AttendanceRegularization::count() + 1);
            $rec = AttendanceRecord::where('employee_id', $emp->id)->where('date', $dateStr)->first();

            $ar = AttendanceRegularization::updateOrCreate(
                [
                    'employee_id' => $emp->id,
                    'date' => $dateStr,
                    'type' => $type,
                ],
                [
                    'code' => $code,
                    'req_in' => $rec?->punch_in,
                    'req_out' => null,
                    'approved_time' => $request->approved_time ?: null,
                    'reason' => $request->reason ?: ($type === 'out_time_exception' ? 'Forgot to punch out — Out Time Exception approved' : 'Management approved early departure'),
                    'status' => 'Approved',
                    'reviewed_by' => $user->id,
                    'reviewed_at' => now(),
                    'remarks' => $request->approved_time
                        ? "Approved departure at {$request->approved_time}"
                        : 'Approved Out Time Exception (forgot punch out)',
                ]
            );

            // Re-sync attendance record for that date
            $this->attendanceService->syncAttendanceForDate($dateStr);
            $createdList[] = $ar;
        }

        $this->auditService->log(
            'Early Departure Approved',
            'Approvals',
            "Super Admin approved early departure for {$emp->name} at {$request->approved_time} for " . count($dates) . " date(s).",
            $user,
            null,
            ['employee' => $emp->name, 'dates' => $dates, 'time' => $request->approved_time],
            $request->ip()
        );

        return response()->json([
            'status' => 'success',
            'message' => "Early departure approval granted for {$emp->name} at {$request->approved_time}.",
            'data' => $createdList,
        ]);
    }

    public function adminApproveLateArrival(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
        }

        $request->validate([
            'employee_id' => 'required|exists:employees,id',
            'date' => 'nullable|date_format:Y-m-d',
            'dates' => 'nullable',
            'approved_time' => 'required|string', // e.g. '10:45'
            'reason' => 'nullable|string',
        ]);

        $rawDates = $request->filled('date')
            ? [$request->input('date')]
            : (is_array($request->dates)
                ? array_values(array_filter(array_map('trim', $request->dates)))
                : array_values(array_filter(array_map('trim', explode(',', (string) $request->input('dates', ''))))));

        if (count($rawDates) !== 1 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawDates[0])) {
            return response()->json([
                'status' => 'error',
                'message' => 'Direct exception approval can only be added for a single valid date (YYYY-MM-DD).',
            ], 422);
        }

        $emp = Employee::findOrFail($request->employee_id);
        $dates = [$rawDates[0]];
        $createdList = [];

        foreach ($dates as $dateStr) {
            $code = 'LA-' . (400 + AttendanceRegularization::count() + 1);

            $ar = AttendanceRegularization::updateOrCreate(
                [
                    'employee_id' => $emp->id,
                    'date' => $dateStr,
                    'type' => 'late_arrival',
                ],
                [
                    'code' => $code,
                    'approved_time' => $request->approved_time,
                    'reason' => $request->reason ?: 'Management approved late arrival',
                    'status' => 'Approved',
                    'reviewed_by' => $user->id,
                    'reviewed_at' => now(),
                    'remarks' => "Approved arrival until {$request->approved_time}",
                ]
            );

            // Re-sync attendance record for that date
            $this->attendanceService->syncAttendanceForDate($dateStr);
            $createdList[] = $ar;
        }

        $this->auditService->log(
            'Late Arrival Approved',
            'Approvals',
            "Super Admin approved late arrival for {$emp->name} until {$request->approved_time} for " . count($dates) . " date(s).",
            $user,
            null,
            ['employee' => $emp->name, 'dates' => $dates, 'time' => $request->approved_time],
            $request->ip()
        );

        return response()->json([
            'status' => 'success',
            'message' => "Late arrival approval granted for {$emp->name} until {$request->approved_time}.",
            'data' => $createdList,
        ]);
    }

    public function adminRevokeApproval(Request $request, $id): JsonResponse
    {
        $user = $request->user();
        if ($user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
        }

        $request->validate([
            'reason' => 'required|string',
        ]);

        $ar = AttendanceRegularization::with('employee')->findOrFail($id);
        $before = $ar->toArray();

        $ar->status = 'Rejected';
        $ar->reviewed_by = $user->id;
        $ar->reviewed_at = now();
        $ar->remarks = "Revoked by Super Admin: {$request->reason}";
        $ar->save();

        // Re-sync date attendance to recalculate penalties
        $dateStr = $ar->date->format('Y-m-d');
        $this->attendanceService->syncAttendanceForDate($dateStr);

        $this->auditService->log(
            'Approval Revoked',
            'Approvals',
            "Revoked {$ar->type} approval {$ar->code} for {$ar->employee->name} on {$dateStr}. Reason: {$request->reason}",
            $user,
            $before,
            $ar->toArray(),
            $request->ip()
        );

        return response()->json([
            'status' => 'success',
            'message' => "Approval {$ar->code} revoked. Attendance deductions have been recalculated.",
            'data' => $ar,
        ]);
    }

    public function adminEditApproval(Request $request, $id): JsonResponse
    {
        $user = $request->user();
        if ($user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
        }

        $request->validate([
            'approved_time' => 'required|string',
            'reason' => 'nullable|string',
        ]);

        $ar = AttendanceRegularization::with('employee')->findOrFail($id);
        $before = $ar->toArray();

        $ar->approved_time = $request->approved_time;
        if ($request->reason) {
            $ar->reason = $request->reason;
        }
        $ar->save();

        $dateStr = $ar->date->format('Y-m-d');
        $this->attendanceService->syncAttendanceForDate($dateStr);

        $this->auditService->log(
            'Approval Edited',
            'Approvals',
            "Edited approval {$ar->code} for {$ar->employee->name}: new approved time {$request->approved_time}.",
            $user,
            $before,
            $ar->toArray(),
            $request->ip()
        );

        return response()->json([
            'status' => 'success',
            'message' => "Approval updated successfully.",
            'data' => $ar,
        ]);
    }

    public function downloadLeaveAttachment(Request $request, int $id): BinaryFileResponse|JsonResponse
    {
        $user = $request->user();
        $leave = LeaveRequest::with('employee')->findOrFail($id);

        if ($user->isEmployee()) {
            if (!$user->employee || (int) $leave->employee_id !== (int) $user->employee->id) {
                return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
            }
        } elseif (!$user->isSuperAdmin()) {
            $userFirmId = $user->employee?->firm_id;
            $leaveFirmId = $leave->employee?->firm_id;
            if (!$userFirmId || !$leaveFirmId || (int) $userFirmId !== (int) $leaveFirmId) {
                return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
            }
        }

        $relativePath = ltrim((string) $leave->attachment_path, '/');
        if ($relativePath === '' || str_contains($relativePath, '..')) {
            return response()->json(['status' => 'error', 'message' => 'Attachment not found.'], 404);
        }

        $disk = null;
        if (Storage::disk('local')->exists($relativePath)) {
            $disk = Storage::disk('local');
        } elseif (Storage::disk('public')->exists($relativePath)) {
            // Backward-compatible fallback for legacy files uploaded prior to private disk migration
            $disk = Storage::disk('public');
        }

        if (!$disk) {
            return response()->json(['status' => 'error', 'message' => 'Attachment file is missing.'], 404);
        }

        return response()->file($disk->path($relativePath), [
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    protected function storePrivateAttachment(UploadedFile $file): string
    {
        $extension = strtolower((string) ($file->guessExtension() ?: $file->getClientOriginalExtension() ?: 'bin'));
        if (!in_array($extension, ['pdf', 'jpg', 'jpeg', 'png'], true)) {
            $extension = 'bin';
        }
        $safeName = Str::uuid()->toString() . '.' . $extension;

        return (string) Storage::disk('local')->putFileAs('leave-attachments', $file, $safeName);
    }
}
