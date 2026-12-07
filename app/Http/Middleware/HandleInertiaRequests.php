<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Keys\ApiKeyService;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();
        $keyCounts = $user instanceof User
            ? app(ApiKeyService::class)->countsForUser($user)
            : ['gemini' => 0, 'cloudflare' => 0, 'max' => (int) config('studio.keys.max_per_provider', 10)];

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $user instanceof User ? [
                    'uuid' => $user->uuid,
                    'name' => $user->name,
                    'email' => $user->email,
                    'avatar_url' => $user->avatar_url,
                    'role' => $user->role->value,
                    'credit_balance' => $user->credit_balance,
                    'locale' => $user->locale,
                    'key_counts' => $keyCounts,
                ] : null,
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
        ];
    }
}
