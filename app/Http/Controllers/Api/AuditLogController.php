<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuditLogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user || !$user->isAdmin()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized action. Restricted to Administrators.'], 403);
        }

        $category = $request->query('category', 'all');
        $userFilter = $request->query('user', 'all');
        $methodFilter = $request->query('method', 'all');
        $search = $request->query('search', '');
        $date = $request->query('date', '');

        $query = AuditLog::orderBy('created_at', 'desc');

        if ($category && $category !== 'all') {
            $query->where('category', $category);
        }

        if ($userFilter && $userFilter !== 'all') {
            $query->where('user_name', $userFilter);
        }

        if ($date) {
            $query->whereDate('created_at', $date);
        }

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('details', 'like', "%{$search}%")
                  ->orWhere('action', 'like', "%{$search}%")
                  ->orWhere('user_name', 'like', "%{$search}%");
            });
        }

        $logs = $query->paginate(50);

        $items = collect($logs->items())->map(function (AuditLog $log) {
            $row = $log->toArray();
            $row['method'] = AuditService::resolveMethodForRecord($log);
            return $row;
        });

        if ($methodFilter && $methodFilter !== 'all') {
            $normalizedTarget = strtolower(trim((string) $methodFilter));
            $items = $items->filter(fn ($row) => strtolower((string) ($row['method'] ?? 'web')) === $normalizedTarget)->values();
        }

        $usersList = AuditLog::select('user_name')->distinct()->pluck('user_name');
        $categoriesList = AuditLog::select('category')->distinct()->pluck('category');
        $methodsList = collect(['Web', 'Mobile'])
            ->merge($items->pluck('method'))
            ->filter()
            ->unique()
            ->values();

        return response()->json([
            'status' => 'success',
            'data' => $items->values()->all(),
            'pagination' => [
                'current_page' => $logs->currentPage(),
                'last_page' => $logs->lastPage(),
                'total' => $logs->total(),
            ],
            'users' => $usersList,
            'categories' => $categoriesList,
            'methods' => $methodsList,
        ]);
    }
}
