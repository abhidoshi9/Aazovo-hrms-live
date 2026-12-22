<?php

namespace App\Http\Middleware;

use App\Services\LicenseService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ValidateClientLicense
{
    public function __construct(protected LicenseService $licenseService)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (!config('license.enabled', false) || $request->is('up')) {
            return $next($request);
        }

        $result = $this->licenseService->evaluate($request->getHost());
        if ($result['valid']) {
            return $next($request);
        }

        if ($request->is('api/*') || $request->expectsJson()) {
            return response()->json([
                'status' => 'error',
                'code' => 'LICENSE_' . strtoupper($result['status']),
                'message' => $result['message'],
                'installation_id' => $result['installation_id'],
                'expires_at' => $result['expires_at'],
            ], 403);
        }

        return response(
            '<h1>Application Licence Required</h1><p>' . e($result['message']) . '</p><p>Installation ID: ' . e($result['installation_id']) . '</p>',
            403,
            ['Content-Type' => 'text/html; charset=UTF-8']
        );
    }
}
