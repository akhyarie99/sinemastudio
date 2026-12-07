<?php

declare(strict_types=1);

use App\Http\Controllers\Auth\GoogleAuthController;
use App\Http\Controllers\Credit\CreditController;
use App\Http\Controllers\Key\ApiKeyController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function (Request $request) {
    if ($request->user() !== null) {
        return redirect()->route('dashboard');
    }

    return Inertia::render('Home');
})->name('home');

Route::middleware('throttle:login')->group(function (): void {
    Route::get('/auth/google/redirect', [GoogleAuthController::class, 'redirect'])->name('auth.google.redirect');
    Route::get('/auth/google/callback', [GoogleAuthController::class, 'callback'])->name('auth.google.callback');
});

Route::post('/logout', [GoogleAuthController::class, 'logout'])
    ->middleware('auth')
    ->name('logout');

Route::middleware(['auth', 'banned', 'device.session'])->group(function (): void {
    Route::get('/dashboard', function () {
        return Inertia::render('Dashboard');
    })->name('dashboard');

    Route::middleware('throttle:api')->prefix('api')->group(function (): void {
        Route::get('/credits', [CreditController::class, 'index'])->name('api.credits.index');

        Route::get('/keys/{provider}', [ApiKeyController::class, 'index'])->name('api.keys.index');
        Route::post('/keys/{provider}', [ApiKeyController::class, 'store'])->name('api.keys.store');
        Route::post('/keys/{provider}/test', [ApiKeyController::class, 'test'])->name('api.keys.test');
        Route::delete('/keys/{provider}/{apiKey}', [ApiKeyController::class, 'destroy'])->name('api.keys.destroy');
    });
});
