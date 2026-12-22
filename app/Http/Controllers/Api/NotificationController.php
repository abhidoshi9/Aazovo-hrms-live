<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\UserDeviceToken;
use App\Models\UserNotification;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $notifications = UserNotification::where('user_id', $user->id)
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        $unreadCount = UserNotification::where('user_id', $user->id)
            ->where('is_read', false)
            ->count();

        return response()->json([
            'status' => 'success',
            'data' => $notifications,
            'unread_count' => $unreadCount,
        ]);
    }

    public function registerDeviceToken(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'expo_push_token' => 'required|string|max:255',
            'platform' => 'nullable|in:android,ios,web',
            'device_name' => 'nullable|string|max:120',
        ]);

        $user = $request->user();
        $token = trim($validated['expo_push_token']);

        $attemptRegistration = function () use ($user, $token, $validated): array {
            return DB::transaction(function () use ($user, $token, $validated): array {
                $existing = UserDeviceToken::with('user:id,is_active')
                    ->where('expo_push_token', $token)
                    ->lockForUpdate()
                    ->first();

                if (!$existing) {
                    $created = UserDeviceToken::create([
                        'user_id' => $user->id,
                        'expo_push_token' => $token,
                        'platform' => $validated['platform'] ?? 'android',
                        'device_name' => $validated['device_name'] ?? null,
                        'is_active' => true,
                        'last_seen_at' => now(),
                    ]);

                    return ['status' => 201, 'record' => $created, 'message' => 'Device push token registered.'];
                }

                // Same authenticated user safely updates / reactivates their own token
                if ((int) $existing->user_id === (int) $user->id) {
                    $existing->update([
                        'platform' => $validated['platform'] ?? $existing->platform ?? 'android',
                        'device_name' => $validated['device_name'] ?? $existing->device_name,
                        'is_active' => true,
                        'last_seen_at' => now(),
                    ]);

                    return ['status' => 200, 'record' => $existing->fresh(), 'message' => 'Device push token updated.'];
                }

                // Reject silent hijacking while bound to another active user with an active registration
                $ownerStillActive = $existing->is_active && $existing->user && $existing->user->is_active;
                if ($ownerStillActive) {
                    return ['status' => 409, 'record' => null, 'message' => 'Device push token is currently active on another account. Sign out of the previous account first.'];
                }

                // Authorized transfer: previous owner explicitly unregistered/logged out or their account was deactivated
                $existing->update([
                    'user_id' => $user->id,
                    'platform' => $validated['platform'] ?? 'android',
                    'device_name' => $validated['device_name'] ?? null,
                    'is_active' => true,
                    'last_seen_at' => now(),
                ]);

                return ['status' => 201, 'record' => $existing->fresh(), 'message' => 'Device push token registered for current account.'];
            });
        };

        try {
            $result = $attemptRegistration();
        } catch (QueryException $e) {
            // Re-run once inside transaction lock if a concurrent insert hit the unique constraint
            $result = $attemptRegistration();
        }

        if ($result['status'] === 409) {
            return response()->json([
                'status' => 'error',
                'code' => 'DEVICE_TOKEN_CONFLICT',
                'message' => $result['message'],
            ], 409);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result['record'],
        ], $result['status']);
    }

    public function unregisterDeviceToken(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'expo_push_token' => 'required|string|max:255',
        ]);

        $token = trim($validated['expo_push_token']);
        $userId = (int) $request->user()->id;

        $existing = UserDeviceToken::where('expo_push_token', $token)->first();
        if ($existing && (int) $existing->user_id !== $userId) {
            return response()->json([
                'status' => 'error',
                'message' => 'Not authorized to unregister this device push token.',
            ], 403);
        }

        UserDeviceToken::where('user_id', $userId)
            ->where('expo_push_token', $token)
            ->update(['is_active' => false]);

        return response()->json([
            'status' => 'success',
            'message' => 'Device push token deactivated.',
        ]);
    }

    public function markRead(Request $request, int $id): JsonResponse
    {
        $notification = UserNotification::where('user_id', $request->user()->id)->findOrFail($id);
        $notification->update([
            'is_read' => true,
            'read_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $notification,
        ]);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        UserNotification::where('user_id', $request->user()->id)
            ->where('is_read', false)
            ->update([
                'is_read' => true,
                'read_at' => now(),
            ]);

        return response()->json([
            'status' => 'success',
            'message' => 'All notifications marked as read.',
        ]);
    }
}
