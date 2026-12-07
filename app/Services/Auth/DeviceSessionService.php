<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Session;

final class DeviceSessionService
{
    private const CACHE_TTL_SECONDS = 86400 * 30;

    public function register(User $user, string $sessionId): void
    {
        $maxDevices = max(1, (int) config('studio.sessions.max_devices', 5));
        $cacheKey = $this->userKey($user->id);

        /** @var array<string, int> $sessions */
        $sessions = Cache::get($cacheKey, []);
        $sessions[$sessionId] = (int) (microtime(true) * 1_000_000);

        // Sort ascending by microsecond timestamp so oldest sessions are evicted first.
        asort($sessions);

        while (count($sessions) > $maxDevices) {
            $oldestId = (string) array_key_first($sessions);
            unset($sessions[$oldestId]);
            $this->revokeSession($oldestId);
        }

        Cache::put($cacheKey, $sessions, self::CACHE_TTL_SECONDS);
    }

    public function remove(User $user, string $sessionId): void
    {
        $cacheKey = $this->userKey($user->id);
        /** @var array<string, int> $sessions */
        $sessions = Cache::get($cacheKey, []);

        if (isset($sessions[$sessionId])) {
            unset($sessions[$sessionId]);
            Cache::put($cacheKey, $sessions, self::CACHE_TTL_SECONDS);
        }
    }

    public function isRevoked(string $sessionId): bool
    {
        return (bool) Cache::get($this->revokedKey($sessionId), false);
    }

    /**
     * @return array<string, int>
     */
    public function activeSessions(User $user): array
    {
        /** @var array<string, int> $sessions */
        $sessions = Cache::get($this->userKey($user->id), []);

        return $sessions;
    }

    private function revokeSession(string $sessionId): void
    {
        Cache::put($this->revokedKey($sessionId), true, self::CACHE_TTL_SECONDS);

        try {
            Session::getHandler()->destroy($sessionId);
        } catch (\Throwable) {
            // Handler destruction is best-effort; middleware checks revokedKey().
        }
    }

    private function userKey(int $userId): string
    {
        return "user:{$userId}:device_sessions";
    }

    private function revokedKey(string $sessionId): string
    {
        return "revoked_session:{$sessionId}";
    }
}
