<?php

declare(strict_types=1);

namespace App\Services\Keys;

use App\Enums\ApiKeyProvider;
use App\Enums\ApiKeyStatus;
use App\Exceptions\ProviderKeyException;
use App\Models\User;
use App\Models\UserApiKey;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

final class KeyPool
{
    /**
     * Acquire the next available valid API key (oldest last_used_at first).
     *
     * @param  list<int>  $excludeKeyIds
     */
    public function acquire(User $user, ApiKeyProvider $provider, array $excludeKeyIds = []): ?UserApiKey
    {
        return DB::transaction(function () use ($user, $provider, $excludeKeyIds): ?UserApiKey {
            // Re-activate expired cooldown keys first.
            UserApiKey::query()
                ->where('user_id', $user->id)
                ->where('provider', $provider)
                ->where('status', ApiKeyStatus::Cooldown)
                ->whereNotNull('cooldown_until')
                ->where('cooldown_until', '<=', now())
                ->update([
                    'status' => ApiKeyStatus::Valid->value,
                    'cooldown_until' => null,
                ]);

            $query = UserApiKey::query()
                ->where('user_id', $user->id)
                ->where('provider', $provider)
                ->where('status', ApiKeyStatus::Valid)
                ->orderByRaw('CASE WHEN last_used_at IS NULL THEN 0 ELSE 1 END, last_used_at ASC, slot ASC');

            if ($excludeKeyIds !== []) {
                $query->whereNotIn('id', $excludeKeyIds);
            }

            /** @var UserApiKey|null $key */
            $key = $query->first();

            if ($key === null) {
                return null;
            }

            $key->forceFill([
                'last_used_at' => now(),
            ])->save();

            return $key;
        });
    }

    public function markSuccess(UserApiKey $key): void
    {
        $key->forceFill([
            'status' => ApiKeyStatus::Valid,
            'fail_count' => 0,
            'cooldown_until' => null,
            'last_error' => null,
            'last_used_at' => now(),
        ])->save();
    }

    public function markCooldown(UserApiKey $key, ?CarbonInterface $until = null, ?string $friendlyError = null): void
    {
        $seconds = (int) config('studio.keys.cooldown_seconds_429', 60);

        $key->forceFill([
            'status' => ApiKeyStatus::Cooldown,
            'cooldown_until' => $until ?? now()->addSeconds($seconds),
            'fail_count' => $key->fail_count + 1,
            'last_error' => $friendlyError ?? 'Kuota key habis sementara (429).',
        ])->save();
    }

    public function markInvalid(UserApiKey $key, ?string $friendlyError = null): void
    {
        $key->forceFill([
            'status' => ApiKeyStatus::Invalid,
            'fail_count' => $key->fail_count + 1,
            'last_error' => $friendlyError ?? 'API key ditolak oleh provider.',
        ])->save();
    }

    /**
     * Execute a provider callback with automatic key rotation on quota/invalid errors.
     *
     * @template T
     *
     * @param  callable(UserApiKey): T  $callback
     * @return T
     */
    public function runWithRotation(User $user, ApiKeyProvider $provider, callable $callback): mixed
    {
        $maxAttempts = max(1, (int) config('studio.keys.max_rotation_attempts', 3));
        $triedIds = [];
        $lastException = null;

        for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
            $key = $this->acquire($user, $provider, $triedIds);

            if ($key === null) {
                break;
            }

            $triedIds[] = $key->id;

            try {
                $result = $callback($key);
                $this->markSuccess($key);

                return $result;
            } catch (ProviderKeyException $e) {
                $lastException = $e;

                if ($e->errorCode === 'KEY_QUOTA') {
                    $this->markCooldown($key, friendlyError: $e->getMessage());

                    continue;
                }

                if ($e->errorCode === 'KEY_INVALID') {
                    $this->markInvalid($key, friendlyError: $e->getMessage());

                    continue;
                }

                throw $e;
            }
        }

        if ($lastException instanceof ProviderKeyException) {
            throw $lastException;
        }

        throw new ProviderKeyException(
            'Tidak ada API key aktif yang tersedia. Silakan periksa atau tambahkan API key Anda.',
            'NO_VALID_KEY',
            retryable: false,
            statusCode: 422,
        );
    }
}
