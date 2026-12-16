<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Announcement;
use App\Models\SiteSetting;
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

        $preferences = $user instanceof User
            ? $user->preferences()->first()
            : null;

        $latestAnnouncement = $user instanceof User
            ? Announcement::query()->where('is_active', true)->orderByDesc('version')->first()
            : null;

        $driveConn = $user instanceof User
            ? $user->driveConnection()->first()
            : null;
        $maxStorageBytes = $user instanceof User && $user->isAdmin()
            ? max((int) config('studio.storage.max_bytes_per_user', 2 * 1024 * 1024 * 1024), 50 * 1024 * 1024 * 1024)
            : (int) config('studio.storage.max_bytes_per_user', 2 * 1024 * 1024 * 1024);
        $usedStorageBytes = $user instanceof User ? (int) $user->storage_used_bytes : 0;

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $user instanceof User ? [
                    'uuid' => $user->uuid,
                    'name' => $user->name,
                    'email' => $user->email,
                    'phone_wa' => $user->phone_wa,
                    'avatar_url' => $user->avatar_url,
                    'role' => $user->role->value,
                    'credit_balance' => $user->credit_balance,
                    'locale' => $user->locale,
                    'key_counts' => $keyCounts,
                    'project_count' => $user->projects()->count(),
                    'storage_info' => [
                        'used_mb' => round($usedStorageBytes / (1024 * 1024), 1),
                        'max_gb' => round($maxStorageBytes / (1024 * 1024 * 1024), 1),
                        'pct' => $maxStorageBytes > 0 ? min(100, (int) round(($usedStorageBytes / $maxStorageBytes) * 100)) : 0,
                        'drive_connected' => $driveConn !== null,
                        'drive_email' => $driveConn?->drive_email,
                        'retention_days' => $driveConn !== null
                            ? (int) $driveConn->retention_days
                            : (int) config('studio.storage.drive_retention_days', 7),
                        'drive_oauth_ready' => ! empty(config('services.google.client_id')),
                    ],
                    'preferences' => [
                        'dismissed_announcement_version' => $preferences !== null ? $preferences->dismissed_announcement_version : 0,
                        'hide_quickguide' => $preferences !== null ? $preferences->hide_quickguide : false,
                    ],
                ] : null,
            ],
            'latest_announcement' => $latestAnnouncement ? [
                'version' => $latestAnnouncement->version,
                'title' => $latestAnnouncement->title,
                'body_md' => $latestAnnouncement->body_md,
                'cta' => $latestAnnouncement->cta,
                'published_at' => $latestAnnouncement->published_at?->toIso8601String(),
            ] : null,
            'site' => [
                'support_whatsapp_url' => SiteSetting::getValue('support_whatsapp_url', [
                    'url' => 'https://wa.me/6281200000000',
                    'label' => 'Live Support WhatsApp',
                ]),
                'tutorial_url' => SiteSetting::getValue('tutorial_url', [
                    'url' => '#tutorial',
                    'video_url' => '',
                ]),
                'api_quota_guide' => SiteSetting::getValue('api_quota_guide', [
                    'gemini' => [],
                    'cloudflare' => [],
                ]),
            ],
            'studio' => [
                'free_renders_per_day' => (int) config('studio.render.free_per_day', 2),
                'extra_render_cost' => (int) config('studio.credits.extra_render_cost', 14),
                'max_keys_per_provider' => (int) config('studio.keys.max_per_provider', 10),
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
        ];
    }
}
