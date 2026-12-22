<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserDeviceToken;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    protected AuditService $auditService;

    public function __construct(AuditService $auditService)
    {
        $this->auditService = $auditService;
    }

    public function login(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
            'device_name' => 'nullable|string|max:120',
        ]);

        $user = User::with(['employee.firm', 'employee.policy', 'employee.shift'])->where('email', $request->email)->first();

        if (!$user || !Hash::check($request->password, $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        if (!$user->is_active) {
            return response()->json(['message' => 'Your account is deactivated. Please contact admin.'], 403);
        }

        $tokenName = trim((string) ($request->input('device_name') ?: 'aazovo-token'));
        $token = $user->createToken($tokenName)->plainTextToken;

        $user->update(['last_login_at' => now()]);

        $this->auditService->log(
            'User Login',
            'Authentication',
            "User {$user->name} logged into the system.",
            $user,
            null,
            null,
            $request->ip()
        );

        return response()->json([
            'status' => 'success',
            'token' => $token,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'avatar' => $user->avatar_url,
                'role' => $user->role,
                'is_active' => (bool) $user->is_active,
                'last_login_at' => $user->last_login_at,
                'preferences' => $user->preferences ?: ['theme' => 'light', 'email_notifications' => true, 'in_app_notifications' => true],
                'created_at' => $user->created_at,
                'employee' => $user->employee,
            ],
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user()->load(['employee.firm', 'employee.policy', 'employee.shift']);
        if (!$user->is_active) {
            $user->currentAccessToken()?->delete();
            UserDeviceToken::where('user_id', $user->id)->where('is_active', true)->update(['is_active' => false]);
            return response()->json(['message' => 'Your account is deactivated. Please contact admin.'], 403);
        }

        return response()->json([
            'status' => 'success',
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'avatar' => $user->avatar_url,
                'role' => $user->role,
                'is_active' => (bool) $user->is_active,
                'last_login_at' => $user->last_login_at,
                'preferences' => $user->preferences ?: ['theme' => 'light', 'email_notifications' => true, 'in_app_notifications' => true],
                'created_at' => $user->created_at,
                'employee' => $user->employee,
            ],
        ]);
    }

    public function sessions(Request $request): JsonResponse
    {
        $user = $request->user();
        $currentId = $user->currentAccessToken()?->id;

        $tokens = $user->tokens()
            ->orderByDesc('last_used_at')
            ->orderByDesc('id')
            ->get(['id', 'name', 'last_used_at', 'created_at'])
            ->map(fn ($t) => [
                'id' => $t->id,
                'name' => $t->name,
                'last_used_at' => $t->last_used_at,
                'created_at' => $t->created_at,
                'is_current' => $currentId === $t->id,
            ]);

        return response()->json([
            'status' => 'success',
            'data' => $tokens,
        ]);
    }

    public function revokeSession(Request $request, int $tokenId): JsonResponse
    {
        $user = $request->user();
        $deleted = $user->tokens()->where('id', $tokenId)->delete();
        if (!$deleted) {
            return response()->json(['status' => 'error', 'message' => 'Session not found.'], 404);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Session revoked.',
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user) {
            $expoToken = trim((string) $request->input('expo_push_token', ''));
            if ($expoToken !== '') {
                UserDeviceToken::where('user_id', $user->id)
                    ->where('expo_push_token', $expoToken)
                    ->update(['is_active' => false]);
            }

            $tokenName = (string) ($user->currentAccessToken()?->name ?? '');
            $logoutMethod = null;
            if (
                str_contains(strtolower((string) $request->header('X-Client-Platform', '')), 'mobile')
                || str_contains(strtolower($tokenName), 'mobile')
                || str_contains(strtolower($tokenName), 'ios')
                || str_contains(strtolower($tokenName), 'android')
            ) {
                $logoutMethod = 'Mobile';
            }

            $user->currentAccessToken()?->delete();
            $this->auditService->log(
                'User Logout',
                'Authentication',
                "User {$user->name} logged out.",
                $user,
                null,
                null,
                $request->ip(),
                $logoutMethod
            );
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Logged out successfully.',
        ]);
    }
}
