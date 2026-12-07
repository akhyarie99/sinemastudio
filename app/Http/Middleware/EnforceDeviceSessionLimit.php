<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Auth\DeviceSessionService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

final class EnforceDeviceSessionLimit
{
    public function __construct(
        private readonly DeviceSessionService $deviceSessionService,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() !== null && $request->hasSession()) {
            $sessionId = $request->session()->getId();

            if ($sessionId !== '' && $this->deviceSessionService->isRevoked($sessionId)) {
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                if ($request->expectsJson() || $request->is('api/*')) {
                    return response()->json([
                        'message' => 'Sesi perangkat ini telah dicabut karena batas maksimum perangkat aktif terlampaui.',
                        'code' => 'SESSION_REVOKED',
                        'retryable' => false,
                    ], 401);
                }

                return redirect()->route('home')->with('error', 'Sesi Anda telah keluar karena akun masuk di perangkat lain.');
            }
        }

        return $next($request);
    }
}
