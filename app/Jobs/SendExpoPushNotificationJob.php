<?php

namespace App\Jobs;

use App\Models\UserDeviceToken;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SendExpoPushNotificationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [5, 15];

    /**
     * @param array<int, array<string, mixed>> $messages
     */
    public function __construct(public array $messages)
    {
    }

    public function handle(): void
    {
        if (empty($this->messages)) {
            return;
        }

        $endpoint = (string) config('services.expo_push.endpoint', 'https://exp.host/--/api/v2/push/send');
        $timeout = max(2, (int) config('services.expo_push.timeout_seconds', 4));

        // Expo Push API accepts up to 100 messages per batch request
        foreach (array_chunk($this->messages, 100) as $batch) {
            $response = Http::timeout($timeout)
                ->acceptJson()
                ->post($endpoint, $batch);

            if ($response->failed()) {
                Log::warning('Expo push batch request failed.', [
                    'status' => $response->status(),
                    'body' => substr($response->body(), 0, 500),
                ]);

                if ($response->serverError() || $response->status() === 429) {
                    $response->throw();
                }

                continue;
            }

            $tickets = $response->json('data');
            if (!is_array($tickets)) {
                continue;
            }

            // Deactivate tokens explicitly rejected as DeviceNotRegistered by Expo
            $staleTokens = [];
            foreach ($tickets as $idx => $ticket) {
                if (
                    is_array($ticket)
                    && ($ticket['status'] ?? null) === 'error'
                    && (($ticket['details']['error'] ?? null) === 'DeviceNotRegistered')
                    && isset($batch[$idx]['to'])
                ) {
                    $staleTokens[] = (string) $batch[$idx]['to'];
                }
            }

            if (!empty($staleTokens)) {
                UserDeviceToken::whereIn('expo_push_token', array_values(array_unique($staleTokens)))
                    ->update(['is_active' => false]);
            }
        }
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('SendExpoPushNotificationJob permanently failed.', [
            'message_count' => count($this->messages),
            'error' => $exception->getMessage(),
        ]);
    }
}
