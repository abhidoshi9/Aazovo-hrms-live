<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\Schema;

class AuditService
{
    public function log(
        string $action,
        string $category = 'General',
        string $details = '',
        ?User $user = null,
        ?array $before = null,
        ?array $after = null,
        ?string $ip = null,
        ?string $method = null
    ): AuditLog {
        $userName = $user ? $user->name : 'System';
        $resolvedMethod = $this->resolveMethod($method, $user, $before, $after, $details);

        $attributes = [
            'user_id' => $user?->id,
            'user_name' => $userName,
            'action' => $action,
            'category' => $category,
            'details' => $details,
            'before_changes' => $before,
            'after_changes' => $after,
            'ip_address' => $ip,
            'created_at' => now(),
        ];

        if (Schema::hasColumn('audit_logs', 'method')) {
            $attributes['method'] = $resolvedMethod;
        }

        return AuditLog::create($attributes);
    }

    public function resolveMethod(
        ?string $explicitMethod = null,
        ?User $user = null,
        ?array $before = null,
        ?array $after = null,
        string $details = ''
    ): string {
        if ($explicitMethod !== null && trim($explicitMethod) !== '') {
            return self::normalizeMethodLabel($explicitMethod);
        }

        $fromPayload = self::inferMethodFromPayload($before, $after, $details);
        if ($fromPayload !== null) {
            return $fromPayload;
        }

        if (app()->bound('request')) {
            $request = request();

            $headerPlatform = trim((string) $request->header('X-Client-Platform', ''));
            if ($headerPlatform !== '') {
                return self::normalizeMethodLabel($headerPlatform);
            }

            $inputSource = trim((string) $request->input('source', ''));
            if ($inputSource !== '') {
                return self::normalizeMethodLabel($inputSource);
            }

            $deviceName = trim((string) $request->input('device_name', ''));
            if ($deviceName !== '' && self::looksLikeMobileString($deviceName)) {
                return 'Mobile';
            }

            $tokenName = (string) ($user?->currentAccessToken()?->name ?? '');
            if ($tokenName !== '' && self::looksLikeMobileString($tokenName)) {
                return 'Mobile';
            }

            $userAgent = (string) $request->userAgent();
            if ($userAgent !== '' && self::looksLikeNativeMobileAgent($userAgent)) {
                return 'Mobile';
            }

            if ($request->path() !== '/' || $request->getMethod() !== 'GET') {
                return 'Web';
            }
        }

        return $user ? 'Web' : 'System';
    }

    public static function resolveMethodForRecord(AuditLog $log): string
    {
        $stored = trim((string) ($log->method ?? ''));
        if ($stored !== '') {
            return self::normalizeMethodLabel($stored);
        }

        $inferred = self::inferMethodFromPayload(
            is_array($log->before_changes) ? $log->before_changes : null,
            is_array($log->after_changes) ? $log->after_changes : null,
            (string) ($log->details ?? '')
        );
        if ($inferred !== null) {
            return $inferred;
        }

        return $log->user_id ? 'Web' : 'System';
    }

    public static function inferMethodFromPayload(?array $before, ?array $after, string $details = ''): ?string
    {
        $payloads = array_filter([$after, $before], fn ($p) => is_array($p));

        foreach ($payloads as $payload) {
            $directSource = data_get($payload, 'source')
                ?? data_get($payload, 'punch.source')
                ?? data_get($payload, 'punch.record.source')
                ?? data_get($payload, 'record.source');

            if (is_string($directSource) && trim($directSource) !== '') {
                return self::normalizeMethodLabel($directSource);
            }

            $todayPunches = data_get($payload, 'punch.today_punches') ?? data_get($payload, 'today_punches');
            if (is_array($todayPunches) && !empty($todayPunches)) {
                $punchType = data_get($payload, 'punch.type');
                $punchTime = data_get($payload, 'punch.time');
                if ($punchType && $punchTime) {
                    foreach (array_reverse($todayPunches) as $p) {
                        if (
                            is_array($p)
                            && ($p['type'] ?? null) === $punchType
                            && !empty($p['source'])
                        ) {
                            return self::normalizeMethodLabel((string) $p['source']);
                        }
                    }
                }
                $lastPunch = end($todayPunches);
                if (is_array($lastPunch) && !empty($lastPunch['source'])) {
                    return self::normalizeMethodLabel((string) $lastPunch['source']);
                }
            }

            $channel = data_get($payload, 'batch.source_channel') ?? data_get($payload, 'source_channel');
            if (is_string($channel) && str_contains(strtolower($channel), 'excel')) {
                return 'Excel';
            }
        }

        $lowerDetails = strtolower($details);
        if (str_contains($lowerDetails, 'zkt excel') || str_contains($lowerDetails, 'via excel')) {
            return 'Excel';
        }

        return null;
    }

    public static function normalizeMethodLabel(string $raw): string
    {
        $clean = strtolower(trim($raw));
        if (str_contains($clean, 'mobile') || str_contains($clean, 'ios') || str_contains($clean, 'android')) {
            return 'Mobile';
        }
        if (str_contains($clean, 'web')) {
            return 'Web';
        }
        if (str_contains($clean, 'excel')) {
            return 'Excel';
        }
        if (str_contains($clean, 'biometric') || str_contains($clean, 'zkt')) {
            return 'Biometric';
        }
        if (str_contains($clean, 'regular')) {
            return 'Web';
        }
        if (str_contains($clean, 'api') || str_contains($clean, 'system')) {
            return ucfirst($clean);
        }

        return ucfirst(trim($raw));
    }

    private static function looksLikeMobileString(string $value): bool
    {
        $lower = strtolower($value);
        return str_contains($lower, 'mobile')
            || str_contains($lower, 'ios')
            || str_contains($lower, 'android')
            || str_contains($lower, 'expo');
    }

    private static function looksLikeNativeMobileAgent(string $ua): bool
    {
        $lower = strtolower($ua);
        if (str_contains($lower, 'okhttp') || str_contains($lower, 'dalvik') || str_contains($lower, 'cfnetwork') || str_contains($lower, 'expo')) {
            return true;
        }
        return false;
    }
}
