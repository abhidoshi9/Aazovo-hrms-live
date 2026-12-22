<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;

// Serve React Frontend SPA for non-API web routes only
Route::fallback(function (Request $request) {
    if ($request->is('api') || $request->is('api/*')) {
        return response()->json([
            'status' => 'error',
            'message' => 'API endpoint not found.',
        ], 404);
    }

    $spaIndex = public_path('index.html');
    if (File::exists($spaIndex)) {
        return response()->file($spaIndex);
    }
    return view('welcome');
});
