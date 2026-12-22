<?php

namespace App\Services;

use App\Jobs\SendExpoPushNotificationJob;
use App\Models\User;
use App\Models\UserDeviceToken;
use App\Models\UserNotification;
use Illuminate\Support\Facades\Log;

class NotificationService
{
    /**
     * Create an in-app notification for a user and dispatch an Expo push notification
     * to any active registered devices if in-app/push preferences allow.
     */
    public function notifyUser(
        User $user,
        string $category,
        string $title,
        string $message,
        ?string $targetRoute = null,
        array $metadata = []
    ): ?UserNotification {
        $result = $this->createInAppAndCollectMessages($user, $category, $title, $message, $targetRoute, $metadata);
        if (!$result['notification']) {
            return null;
        }

        $this->dispatchPushMessages($result['messages']);

        return $result['notification'];
    }

    /**
     * Notify all active Super Admins plus active Admin/HR users belonging strictly to the target firm.
     * Never falls back to global Admin/HR delivery when firmId or linked Employee firm_id is missing.
     */
    public function notifyHrManagersAndAdmins(
        string $category,
        string $title,
        string $message,
        ?string $targetRoute = null,
        array $metadata = [],
        ?int $firmId = null
    ): void {
        $recipients = User::with('employee:id,user_id,firm_id')
            ->where('is_active', true)
            ->where(function ($query) use ($firmId) {
                // Super Admin always receives notifications across all firms
                $query->where('role', 'super_admin');

                // Admin and HR only receive notifications for their own linked employee firm
                if ($firmId !== null) {
                    $query->orWhere(function ($firmScoped) use ($firmId) {
                        $firmScoped->whereIn('role', ['admin', 'hr'])
                            ->whereHas('employee', fn ($eq) => $eq->where('firm_id', $firmId));
                    });
                }
            })
            ->get();

        $allPushMessages = [];
        $seenTokens = [];

        foreach ($recipients as $recipient) {
            $res = $this->createInAppAndCollectMessages(
                $recipient,
                $category,
                $title,
                $message,
                $targetRoute,
                $metadata
            );

            foreach ($res['messages'] as $msg) {
                $tokenKey = (string) ($msg['to'] ?? '');
                if ($tokenKey !== '' && !isset($seenTokens[$tokenKey])) {
                    $seenTokens[$tokenKey] = true;
                    $allPushMessages[] = $msg;
                }
            }
        }

        $this->dispatchPushMessages($allPushMessages);
    }

    /**
     * Persist deduplicated in-app notification and build push messages without blocking on HTTP calls.
     *
     * @return array{notification: ?UserNotification, messages: array<int, array<string, mixed>>}
     */
    protected function createInAppAndCollectMessages(
        User $user,
        string $category,
        string $title,
        string $message,
        ?string $targetRoute = null,
        array $metadata = []
    ): array {
        if (!$user->is_active) {
            return ['notification' => null, 'messages' => []];
        }

        $prefs = $user->preferences ?: ['in_app_notifications' => true];
        if (array_key_exists('in_app_notifications', $prefs) && $prefs['in_app_notifications'] === false) {
            return ['notification' => null, 'messages' => []];
        }

        // Deduplicate rapid identical notifications within 60 seconds
        $recentDuplicate = UserNotification::where('user_id', $user->id)
            ->where('category', $category)
            ->where('title', $title)
            ->where('message', $message)
            ->where('created_at', '>=', now()->subMinute())
            ->first();

        if ($recentDuplicate) {
            return ['notification' => $recentDuplicate, 'messages' => []];
        }

        $notification = UserNotification::create([
            'user_id' => $user->id,
            'category' => $category,
            'title' => $title,
            'message' => $message,
            'target_route' => $targetRoute,
            'metadata' => $metadata,
            'is_read' => false,
        ]);

        $tokens = UserDeviceToken::where('user_id', $user->id)
            ->where('is_active', true)
            ->pluck('expo_push_token')
            ->unique()
            ->values()
            ->all();

        $messages = [];
        if (!empty($tokens)) {
            $messages = array_map(fn (string $token) => [
                'to' => $token,
                'sound' => 'default',
                'title' => $title,
                'body' => $message,
                'data' => [
                    'notification_id' => $notification->id,
                    'category' => $category,
                    'target_route' => $targetRoute,
                ],
            ], $tokens);
        }

        return ['notification' => $notification, 'messages' => $messages];
    }

    /**
     * Dispatch Expo push messages either onto Laravel's queue (when worker is enabled)
     * or after the HTTP response finishes so requests never block on Expo push latency.
     *
     * @param array<int, array<string, mixed>> $messages
     */
    protected function dispatchPushMessages(array $messages): void
    {
        if (empty($messages) || app()->environment('testing')) {
            return;
        }

        try {
            if (config('services.expo_push.queue_enabled') && config('queue.default') !== 'sync') {
                SendExpoPushNotificationJob::dispatch($messages)
                    ->onQueue((string) config('services.expo_push.queue_name', 'default'));
            } else {
                SendExpoPushNotificationJob::dispatchAfterResponse($messages);
            }
        } catch (\Throwable $e) {
            // Never allow push dispatch issues to fail or undo saved in-app notifications
            Log::warning('Failed to schedule Expo push notification dispatch.', [
                'error' => $e->getMessage(),
                'message_count' => count($messages),
            ]);
        }
    }
}
