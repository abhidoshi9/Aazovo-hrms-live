<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Holiday;
use App\Models\WeeklyOff;
use App\Services\AttendanceService;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HolidayController extends Controller
{
    protected AttendanceService $attendanceService;
    protected AuditService $auditService;

    public function __construct(AttendanceService $attendanceService, AuditService $auditService)
    {
        $this->attendanceService = $attendanceService;
        $this->auditService = $auditService;
    }

    public function index(Request $request): JsonResponse
    {
        $year = $request->query('year', '2026');
        $firm = $request->query('firm', 'all');

        $query = Holiday::where('date', 'like', "{$year}%")->orderBy('date', 'asc');

        if ($firm && $firm !== 'all') {
            $query->where(function ($q) use ($firm) {
                $q->where('applies_to', 'all')->orWhere('applies_to', $firm);
            });
        }

        $holidays = $query->get();
        $weeklyOffs = WeeklyOff::orderBy('day_of_week')->get();

        return response()->json([
            'status' => 'success',
            'holidays' => $holidays,
            'weekly_offs' => $weeklyOffs,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
        }

        $request->validate([
            'name' => 'required|string',
            'date' => 'required|date',
            'applies_to' => 'required|string',
        ]);

        $code = 'HOL-' . (Holiday::count() + 1);

        $holiday = Holiday::create([
            'code' => $code,
            'name' => $request->name,
            'date' => $request->date,
            'applies_to' => $request->applies_to,
        ]);

        // Re-sync attendance for that date so it reflects the holiday
        $this->attendanceService->syncAttendanceForDate($request->date);

        $this->auditService->log(
            'Holiday Created',
            'Holidays',
            "Added holiday '{$request->name}' on {$request->date} (Applies to: {$request->applies_to}).",
            $user,
            null,
            $holiday->toArray(),
            $request->ip()
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Holiday added successfully.',
            'data' => $holiday,
        ], 201);
    }

    public function update(Request $request, $id): JsonResponse
    {
        $user = $request->user();
        if ($user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
        }

        $holiday = Holiday::findOrFail($id);
        $before = $holiday->toArray();

        $request->validate([
            'name' => 'required|string',
            'date' => 'required|date',
            'applies_to' => 'required|string',
        ]);

        $oldDate = $holiday->date->format('Y-m-d');

        $holiday->update([
            'name' => $request->name,
            'date' => $request->date,
            'applies_to' => $request->applies_to,
        ]);

        $this->attendanceService->syncAttendanceForDate($oldDate);
        $this->attendanceService->syncAttendanceForDate($request->date);

        $this->auditService->log(
            'Holiday Updated',
            'Holidays',
            "Updated holiday '{$holiday->name}' on {$holiday->date}.",
            $user,
            $before,
            $holiday->toArray(),
            $request->ip()
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Holiday updated successfully.',
            'data' => $holiday,
        ]);
    }

    public function destroy(Request $request, $id): JsonResponse
    {
        $user = $request->user();
        if ($user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
        }

        $holiday = Holiday::findOrFail($id);
        $date = $holiday->date->format('Y-m-d');
        $name = $holiday->name;
        $before = $holiday->toArray();

        $holiday->delete();

        // Re-sync attendance for that date
        $this->attendanceService->syncAttendanceForDate($date);

        $this->auditService->log(
            'Holiday Deleted',
            'Holidays',
            "Deleted holiday '{$name}' on {$date}.",
            $user,
            $before,
            null,
            $request->ip()
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Holiday removed successfully.',
        ]);
    }

    public function toggleWeeklyOff(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->isEmployee()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action.'], 403);
        }

        $request->validate([
            'day_of_week' => 'required|integer|between:0,6',
        ]);

        $day = (int) $request->day_of_week;
        $wo = WeeklyOff::firstOrCreate(['day_of_week' => $day], ['is_active' => false]);
        $wo->is_active = !$wo->is_active;
        $wo->save();

        $dayNames = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
        $dayName = $dayNames[$day] ?? "Day {$day}";
        $stateText = $wo->is_active ? 'enabled' : 'disabled';

        $this->auditService->log(
            'Weekly Off Toggled',
            'Holidays',
            "Weekly off for {$dayName} was {$stateText}.",
            $user,
            null,
            ['day_of_week' => $day, 'is_active' => $wo->is_active],
            $request->ip()
        );

        return response()->json([
            'status' => 'success',
            'message' => "{$dayName} weekly off {$stateText}.",
            'weekly_offs' => WeeklyOff::orderBy('day_of_week')->get(),
        ]);
    }
}
