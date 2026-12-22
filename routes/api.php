<?php

use App\Http\Controllers\Api\ApprovalController;
use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\AttendanceImportController;
use App\Http\Controllers\Api\AttendancePayrollSettingsController;
use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\DocumentController;
use App\Http\Controllers\Api\EmployeeDeviceMappingController;
use App\Http\Controllers\Api\FirmController;
use App\Http\Controllers\Api\GeoFenceController;
use App\Http\Controllers\Api\HolidayController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\PayrollController;
use App\Http\Controllers\Api\PolicyController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\UserController;
use Illuminate\Support\Facades\Route;

// Public Auth Route
Route::post('/login', [AuthController::class, 'login'])->name('login');

// Protected Routes
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/auth/sessions', [AuthController::class, 'sessions']);
    Route::delete('/auth/sessions/{tokenId}', [AuthController::class, 'revokeSession']);

    // Notifications & Mobile Device Push Tokens
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::post('/notifications/device-token', [NotificationController::class, 'registerDeviceToken']);
    Route::delete('/notifications/device-token', [NotificationController::class, 'unregisterDeviceToken']);
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead']);
    Route::post('/notifications/{id}/read', [NotificationController::class, 'markRead']);

    // Module 1: Dashboard
    Route::get('/dashboard/stats', [DashboardController::class, 'stats']);

    // Module 2: Attendance
    Route::get('/attendance', [AttendanceController::class, 'index']);
    Route::get('/attendance/history', [AttendanceController::class, 'history']);
    Route::get('/attendance/punches', [AttendanceController::class, 'getPunches']);
    Route::post('/attendance/punch', [AttendanceController::class, 'punch']);
    Route::post('/attendance/regularize-time', [AttendanceController::class, 'regularizeTime']);
    Route::post('/attendance/reprocess', [AttendanceController::class, 'reprocess']);
    Route::get('/attendance/columns', [AttendanceController::class, 'getColumns']);
    Route::post('/attendance/columns', [AttendanceController::class, 'saveColumns']);
    Route::get('/attendance/imports', [AttendanceImportController::class, 'index']);
    Route::post('/attendance/imports/preview', [AttendanceImportController::class, 'preview']);
    Route::get('/attendance/imports/{id}', [AttendanceImportController::class, 'show']);
    Route::post('/attendance/imports/{id}/repreview', [AttendanceImportController::class, 'repreview']);
    Route::post('/attendance/imports/{id}/commit', [AttendanceImportController::class, 'commit']);

    // Module 3: Approvals
    Route::get('/approvals/leaves', [ApprovalController::class, 'leaves']);
    Route::post('/approvals/leaves', [ApprovalController::class, 'storeLeave']);
    Route::get('/approvals/leaves/{id}/attachment', [ApprovalController::class, 'downloadLeaveAttachment']);
    Route::post('/approvals/leaves/{id}/approve', [ApprovalController::class, 'approveLeave']);
    Route::post('/approvals/leaves/{id}/reject', [ApprovalController::class, 'rejectLeave']);
    Route::post('/approvals/leaves/{id}/cancel', [ApprovalController::class, 'cancelLeave']);
    Route::post('/approvals/leaves/bulk', [ApprovalController::class, 'bulkLeaves']);

    Route::get('/approvals/regularizations', [ApprovalController::class, 'regularizations']);
    Route::post('/approvals/regularizations', [ApprovalController::class, 'storeRegularization']);
    Route::post('/approvals/regularizations/{id}/approve', [ApprovalController::class, 'approveRegularization']);
    Route::post('/approvals/regularizations/{id}/reject', [ApprovalController::class, 'rejectRegularization']);
    Route::post('/approvals/regularizations/bulk', [ApprovalController::class, 'bulkRegularizations']);

    // Admin Direct Exception Management (Early Departure & Late Arrival)
    Route::post('/approvals/admin/early-departure', [ApprovalController::class, 'adminApproveEarlyDeparture']);
    Route::post('/approvals/admin/late-arrival', [ApprovalController::class, 'adminApproveLateArrival']);
    Route::post('/approvals/admin/revoke/{id}', [ApprovalController::class, 'adminRevokeApproval']);
    Route::put('/approvals/admin/edit/{id}', [ApprovalController::class, 'adminEditApproval']);

    // Dedicated Dynamic Attendance & Payroll Settings (Super Admin)
    Route::get('/settings/attendance-payroll', [AttendancePayrollSettingsController::class, 'index']);
    Route::post('/settings/attendance-payroll', [AttendancePayrollSettingsController::class, 'update']);

    // Module 4: Holidays
    Route::get('/holidays', [HolidayController::class, 'index']);
    Route::post('/holidays', [HolidayController::class, 'store']);
    Route::put('/holidays/{id}', [HolidayController::class, 'update']);
    Route::delete('/holidays/{id}', [HolidayController::class, 'destroy']);
    Route::post('/weekly-offs/toggle', [HolidayController::class, 'toggleWeeklyOff']);

    // Module 5: Payroll
    Route::get('/payroll', [PayrollController::class, 'index']);
    Route::get('/payroll/attendance-meta', [PayrollController::class, 'attendanceMeta']);
    Route::post('/payroll/preview-attendance', [PayrollController::class, 'previewAttendance']);
    Route::post('/payroll/save-attendance', [PayrollController::class, 'saveAttendance']);
    Route::post('/payroll/submit-attendance', [PayrollController::class, 'submitAttendance']);
    Route::post('/payroll/reopen-attendance', [PayrollController::class, 'reopenAttendance']);
    Route::post('/payroll/include-all', [PayrollController::class, 'includeAllEmployees']);
    Route::post('/payroll/run', [PayrollController::class, 'runPayroll']);
    Route::post('/payroll/finalize', [PayrollController::class, 'finalizeMonth']);
    Route::post('/payroll/reopen', [PayrollController::class, 'reopenMonth']);
    Route::get('/payroll/structures', [PayrollController::class, 'structures']);
    Route::post('/payroll/structures', [PayrollController::class, 'storeStructure']);
    Route::post('/payroll/structures/assign', [PayrollController::class, 'assignStructure']);
    Route::get('/payroll/components', [PayrollController::class, 'components']);
    Route::post('/payroll/components', [PayrollController::class, 'saveComponent']);
    Route::put('/payroll/components/{id}', [PayrollController::class, 'saveComponent']);
    Route::delete('/payroll/components/{id}', [PayrollController::class, 'deleteComponent']);
    Route::get('/payroll/adhoc', [PayrollController::class, 'listAdhoc']);
    Route::post('/payroll/adhoc', [PayrollController::class, 'storeAdhoc']);
    Route::delete('/payroll/adhoc/{id}', [PayrollController::class, 'deleteAdhoc']);
    Route::get('/payroll/recalculation-alerts', [PayrollController::class, 'recalculationAlerts']);
    Route::post('/payroll/recalculate', [PayrollController::class, 'recalculateAffected']);
    Route::post('/payroll/recalculation-alerts/{id}/authorize-arrears', [PayrollController::class, 'authorizeArrears']);
    Route::post('/payroll/adhoc/{id}/authorize', [PayrollController::class, 'authorizeAdhoc']);

    // Module 6: Policy Master & Shifts
    Route::get('/policies', [PolicyController::class, 'index']);
    Route::get('/policies/{id}/history', [PolicyController::class, 'history']);
    Route::post('/policies/shifts', [PolicyController::class, 'saveShift']);
    Route::put('/policies/shifts/{id}', [PolicyController::class, 'saveShift']);
    Route::delete('/policies/shifts/{id}', [PolicyController::class, 'deleteShift']);
    Route::post('/policies', [PolicyController::class, 'savePolicy']);
    Route::put('/policies/{id}', [PolicyController::class, 'savePolicy']);
    Route::delete('/policies/{id}', [PolicyController::class, 'deletePolicy']);
    Route::post('/policies/assign-policy', [PolicyController::class, 'assignPolicy']);
    Route::post('/policies/assign-shift', [PolicyController::class, 'assignShift']);
    Route::post('/policies/test-day', [PolicyController::class, 'testDay']);

    // Module 7: Geo-Fence
    Route::get('/geo-fences', [GeoFenceController::class, 'index']);
    Route::post('/geo-fences/check-live', [GeoFenceController::class, 'checkLive']);
    Route::post('/geo-fences', [GeoFenceController::class, 'store']);
    Route::put('/geo-fences/{id}', [GeoFenceController::class, 'update']);
    Route::delete('/geo-fences/{id}', [GeoFenceController::class, 'destroy']);
    Route::post('/geo-fences/setting', [GeoFenceController::class, 'updateSetting']);
    Route::post('/geo-fences/toggle-employee', [GeoFenceController::class, 'toggleEmployeeGeo']);

    // Module 8: Documents
    Route::get('/documents/templates', [DocumentController::class, 'templates']);
    Route::post('/documents/templates', [DocumentController::class, 'saveTemplate']);
    Route::put('/documents/templates/{id}', [DocumentController::class, 'saveTemplate']);
    Route::delete('/documents/templates/{id}', [DocumentController::class, 'deleteTemplate']);
    Route::post('/documents/generate', [DocumentController::class, 'generate']);
    Route::get('/documents/my-documents', [DocumentController::class, 'myDocuments']);

    // Module 9: Reports
    Route::get('/reports', [ReportController::class, 'generate']);

    // Module 10: Audit Log
    Route::get('/audit-logs', [AuditLogController::class, 'index']);

    // Module 11: My Profile & Account Settings (All Authenticated Users)
    Route::get('/profile', [ProfileController::class, 'getProfile']);
    Route::put('/profile', [ProfileController::class, 'updateProfile']);
    Route::post('/profile/avatar', [ProfileController::class, 'uploadAvatar']);
    Route::delete('/profile/avatar', [ProfileController::class, 'removeAvatar']);
    Route::put('/profile/password', [ProfileController::class, 'updatePassword']);
    Route::put('/profile/preferences', [ProfileController::class, 'updatePreferences']);

    // Module 12: Admin User Management & Employee Onboarding (Admin Only)
    Route::get('/firms', [FirmController::class, 'index']);
    Route::post('/firms', [FirmController::class, 'store']);
    Route::put('/firms/{id}', [FirmController::class, 'update']);
    Route::delete('/firms/{id}', [FirmController::class, 'destroy']);

    Route::get('/users/metadata', [UserController::class, 'metadata']);
    Route::get('/users-metadata', [UserController::class, 'metadata']);
    Route::post('/users/import-aazovo', [UserController::class, 'importFromAazovoApi']);
    Route::get('/employee-device-mappings', [EmployeeDeviceMappingController::class, 'index']);
    Route::post('/employee-device-mappings', [EmployeeDeviceMappingController::class, 'store']);
    Route::put('/employee-device-mappings/{id}', [EmployeeDeviceMappingController::class, 'update']);
    Route::delete('/employee-device-mappings/{id}', [EmployeeDeviceMappingController::class, 'destroy']);
    Route::get('/users', [UserController::class, 'index']);
    Route::get('/users/{id}', [UserController::class, 'show']);
    Route::post('/users', [UserController::class, 'store']);
    Route::put('/users/{id}', [UserController::class, 'update']);
    Route::match(['put', 'patch'], '/users/{id}/role', [UserController::class, 'changeRole']);
    Route::match(['put', 'patch', 'post'], '/users/{id}/reset-password', [UserController::class, 'resetPassword']);
});
