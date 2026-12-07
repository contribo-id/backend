<?php

use App\Http\Controllers\Auth\GitHubAuthController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Swagger UI hanya di development: tidak dibuka di production.
if (app()->environment('local')) {
    Route::view('/docs', 'swagger');
    Route::get('/docs/openapi.yaml', fn () => response()->file(base_path('docs/openapi.yaml'), ['Content-Type' => 'application/yaml']));
}

// Login GitHub butuh sesi, karena itu berada di grup web (bukan api).
Route::middleware('throttle:auth')->group(function () {
    Route::get('/auth/github/redirect', [GitHubAuthController::class, 'redirect']);
    Route::get('/auth/github/callback', [GitHubAuthController::class, 'callback']);
});

Route::post('/logout', [GitHubAuthController::class, 'logout'])->middleware('auth');
