<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

final class EnsureNotBanned
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && $user->is_banned) {
            $reason = $user->banned_reason;

            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'message' => 'Akun Anda sedang diblokir.',
                    'code' => 'ACCOUNT_BANNED',
                    'retryable' => false,
                    'reason' => $reason,
                ], 403);
            }

            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return Inertia::render('Auth/Banned', [
                'reason' => $reason,
            ])->toResponse($request)->setStatusCode(403);
        }

        return $next($request);
    }
}
