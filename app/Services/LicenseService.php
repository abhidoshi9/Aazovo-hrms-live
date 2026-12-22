<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class LicenseService
{
    public function getInstallationId(): string
    {
        $configured = (string) config('license.installation_id', '');
        if ($configured !== '') {
            return $configured;
        }

        $path = (string) config('license.installation_id_file', storage_path('app/license-installation.id'));
        if (is_file($path)) {
            $existing = trim((string) @file_get_contents($path));
            if ($existing !== '') {
                return $existing;
            }
        }

        $generated = 'AZV-INST-' . strtoupper(Str::random(12));
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($path, $generated);

        return $generated;
    }

    /**
     * Evaluate client licence validity with offline grace support and remote cache fallback.
     *
     * @return array{
     *   valid: bool,
     *   status: string,
     *   message: string,
     *   domain: string,
     *   installation_id: string,
     *   expires_at: ?string,
     *   support_until: ?string,
     *   support_active: ?bool,
     *   offline_grace_active: bool
     * }
     */
    public function evaluate(?string $requestHost = null, bool $forceRemoteRefresh = false): array
    {
        $installationId = $this->getInstallationId();
        $configuredDomain = strtolower(trim((string) config('license.domain', '')));
        $expiresAt = trim((string) config('license.expires_at', '')) ?: null;
        $supportUntil = trim((string) config('license.support_until', '')) ?: null;
        $supportActive = $supportUntil ? !Carbon::parse($supportUntil)->endOfDay()->isPast() : null;

        if (!config('license.enabled', false)) {
            return [
                'valid' => true,
                'status' => 'disabled',
                'message' => 'Licensing enforcement is disabled.',
                'domain' => $configuredDomain,
                'installation_id' => $installationId,
                'expires_at' => $expiresAt,
                'support_until' => $supportUntil,
                'support_active' => $supportActive,
                'offline_grace_active' => false,
            ];
        }

        $key = trim((string) config('license.key', ''));
        if ($key === '') {
            return $this->fail('missing_key', 'Application licence key is not configured.', $configuredDomain, $installationId, $expiresAt, $supportUntil, $supportActive);
        }

        // Domain validation when running under an HTTP host (CLI/Cron skips host header checks; localhost allowed if configured)
        $host = strtolower(trim((string) ($requestHost ?? '')));
        if ($host !== '' && $configuredDomain !== '') {
            $cleanHost = preg_replace('/:\d+$/', '', $host);
            $isLocalHost = in_array($cleanHost, ['localhost', '127.0.0.1'], true);
            if (!$isLocalHost && $cleanHost !== $configuredDomain) {
                return $this->fail(
                    'domain_mismatch',
                    "Licence is not registered for host '{$cleanHost}'.",
                    $configuredDomain,
                    $installationId,
                    $expiresAt,
                    $supportUntil,
                    $supportActive
                );
            }
        }

        // Optional HMAC signature verification if server-side secret is supplied (format: CODE.HEX_SIGNATURE)
        $hmacSecret = (string) config('license.hmac_secret', '');
        if ($hmacSecret !== '' && str_contains($key, '.')) {
            [$payloadPart, $sigPart] = explode('.', $key, 2);
            $expected = hash_hmac('sha256', $payloadPart . '|' . $configuredDomain, $hmacSecret);
            if (!hash_equals($expected, strtolower(trim($sigPart)))) {
                return $this->fail('invalid_signature', 'Licence signature verification failed.', $configuredDomain, $installationId, $expiresAt, $supportUntil, $supportActive);
            }
        }

        $graceDays = (int) config('license.offline_grace_days', 14);

        // Local expiration check
        if ($expiresAt) {
            $expEnd = Carbon::parse($expiresAt)->endOfDay();
            if ($expEnd->isPast()) {
                return $this->fail('expired', "Application licence expired on {$expiresAt}.", $configuredDomain, $installationId, $expiresAt, $supportUntil, $supportActive);
            }
        }

        // Remote validation endpoint (optional) with offline grace window on transient outages
        $endpoint = trim((string) config('license.endpoint', ''));
        if ($endpoint !== '') {
            $state = $this->readState();
            $lastCheckedAt = !empty($state['last_checked_at']) ? Carbon::parse($state['last_checked_at']) : null;
            $needsRemoteCheck = $forceRemoteRefresh || !$lastCheckedAt || $lastCheckedAt->diffInHours(now()) >= 12;

            if ($needsRemoteCheck) {
                try {
                    $response = Http::timeout((int) config('license.request_timeout_seconds', 4))
                        ->acceptJson()
                        ->post($endpoint, [
                            'license_key' => $key,
                            'domain' => $configuredDomain ?: $host,
                            'installation_id' => $installationId,
                        ]);

                    if ($response->successful()) {
                        $body = $response->json() ?? [];
                        $remoteValid = (bool) ($body['valid'] ?? true);
                        $remoteStatus = (string) ($body['status'] ?? ($remoteValid ? 'active' : 'revoked'));
                        $remoteExpires = isset($body['expires_at']) ? (string) $body['expires_at'] : $expiresAt;
                        $remoteSupport = isset($body['support_until']) ? (string) $body['support_until'] : $supportUntil;

                        $this->writeState([
                            'status' => $remoteStatus,
                            'valid' => $remoteValid,
                            'last_verified_at' => $remoteValid ? now()->toIso8601String() : ($state['last_verified_at'] ?? null),
                            'last_checked_at' => now()->toIso8601String(),
                            'expires_at' => $remoteExpires,
                            'support_until' => $remoteSupport,
                            'message' => (string) ($body['message'] ?? ''),
                        ]);

                        if (!$remoteValid) {
                            return $this->fail(
                                $remoteStatus,
                                (string) ($body['message'] ?? 'Licence was rejected by the licensing authority.'),
                                $configuredDomain,
                                $installationId,
                                $remoteExpires,
                                $remoteSupport,
                                $remoteSupport ? !Carbon::parse($remoteSupport)->endOfDay()->isPast() : $supportActive
                            );
                        }
                    } else {
                        return $this->evaluateGraceWindow($state, $graceDays, $configuredDomain, $installationId, $expiresAt, $supportUntil, $supportActive);
                    }
                } catch (\Throwable $e) {
                    return $this->evaluateGraceWindow($state, $graceDays, $configuredDomain, $installationId, $expiresAt, $supportUntil, $supportActive);
                }
            } elseif (($state['status'] ?? 'active') !== 'active' && !empty($state['checked_once'])) {
                return $this->evaluateGraceWindow($state, $graceDays, $configuredDomain, $installationId, $expiresAt, $supportUntil, $supportActive);
            }
        }

        return [
            'valid' => true,
            'status' => 'active',
            'message' => 'Licence is valid.',
            'domain' => $configuredDomain,
            'installation_id' => $installationId,
            'expires_at' => $expiresAt,
            'support_until' => $supportUntil,
            'support_active' => $supportActive,
            'offline_grace_active' => false,
        ];
    }

    protected function evaluateGraceWindow(
        array $state,
        int $graceDays,
        string $domain,
        string $installationId,
        ?string $expiresAt,
        ?string $supportUntil,
        ?bool $supportActive
    ): array {
        $lastVerifiedAt = !empty($state['last_verified_at']) ? Carbon::parse($state['last_verified_at']) : null;
        if ($lastVerifiedAt && $lastVerifiedAt->copy()->addDays($graceDays)->isFuture()) {
            return [
                'valid' => true,
                'status' => 'grace_period',
                'message' => "Licensing server unreachable; operating inside {$graceDays}-day offline grace window.",
                'domain' => $domain,
                'installation_id' => $installationId,
                'expires_at' => $expiresAt,
                'support_until' => $supportUntil,
                'support_active' => $supportActive,
                'offline_grace_active' => true,
            ];
        }

        // Initial deployment without prior network verification still honors offline grace before blocking
        if (!$lastVerifiedAt && $graceDays > 0) {
            $this->writeState([
                'status' => 'grace_period',
                'valid' => true,
                'last_verified_at' => now()->toIso8601String(),
                'last_checked_at' => now()->toIso8601String(),
                'checked_once' => true,
            ]);

            return [
                'valid' => true,
                'status' => 'grace_period',
                'message' => "Initial offline grace period started ({$graceDays} days).",
                'domain' => $domain,
                'installation_id' => $installationId,
                'expires_at' => $expiresAt,
                'support_until' => $supportUntil,
                'support_active' => $supportActive,
                'offline_grace_active' => true,
            ];
        }

        return $this->fail(
            'offline_grace_exceeded',
            'Unable to verify licence online and offline grace period has expired.',
            $domain,
            $installationId,
            $expiresAt,
            $supportUntil,
            $supportActive
        );
    }

    protected function fail(
        string $status,
        string $message,
        string $domain,
        string $installationId,
        ?string $expiresAt,
        ?string $supportUntil,
        ?bool $supportActive
    ): array {
        return [
            'valid' => false,
            'status' => $status,
            'message' => $message,
            'domain' => $domain,
            'installation_id' => $installationId,
            'expires_at' => $expiresAt,
            'support_until' => $supportUntil,
            'support_active' => $supportActive,
            'offline_grace_active' => false,
        ];
    }

    protected function readState(): array
    {
        $file = (string) config('license.state_file', storage_path('app/license-state.json'));
        if (!is_file($file)) {
            return [];
        }
        $decoded = json_decode((string) @file_get_contents($file), true);
        return is_array($decoded) ? $decoded : [];
    }

    protected function writeState(array $data): void
    {
        $file = (string) config('license.state_file', storage_path('app/license-state.json'));
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT));
    }
}
