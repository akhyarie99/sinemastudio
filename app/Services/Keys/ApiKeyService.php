<?php

declare(strict_types=1);

namespace App\Services\Keys;

use App\Enums\ApiKeyProvider;
use App\Enums\ApiKeyStatus;
use App\Exceptions\ProviderKeyException;
use App\Models\User;
use App\Models\UserApiKey;
use Illuminate\Support\Facades\Crypt;

final class ApiKeyService
{
    public function __construct(
        private readonly ApiKeyVerifier $verifier,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listForUser(User $user, ApiKeyProvider $provider): array
    {
        return UserApiKey::query()
            ->where('user_id', $user->id)
            ->where('provider', $provider)
            ->orderBy('slot')
            ->get()
            ->map(fn (UserApiKey $key): array => $this->toPublicArray($key))
            ->values()
            ->all();
    }

    /**
     * @return array{gemini: int, cloudflare: int, max: int}
     */
    public function countsForUser(User $user): array
    {
        $counts = UserApiKey::query()
            ->where('user_id', $user->id)
            ->selectRaw('provider, COUNT(*) as total')
            ->groupBy('provider')
            ->pluck('total', 'provider');

        return [
            'gemini' => (int) ($counts[ApiKeyProvider::Gemini->value] ?? 0),
            'cloudflare' => (int) ($counts[ApiKeyProvider::Cloudflare->value] ?? 0),
            'max' => (int) config('studio.keys.max_per_provider', 10),
        ];
    }

    /**
     * @param  array<string, string>  $credentials
     */
    public function store(User $user, ApiKeyProvider $provider, array $credentials, ?string $label = null): UserApiKey
    {
        $max = (int) config('studio.keys.max_per_provider', 10);
        $existingKeys = UserApiKey::query()
            ->where('user_id', $user->id)
            ->where('provider', $provider)
            ->orderBy('slot')
            ->get();

        if ($existingKeys->count() >= $max) {
            throw new ProviderKeyException(
                "Batas maksimal {$max} API key untuk provider ini telah tercapai.",
                'KEY_LIMIT_REACHED',
            );
        }

        $normalized = $this->normalizeCredentials($provider, $credentials);
        $fingerprint = $this->fingerprint($provider, $normalized);

        foreach ($existingKeys as $existing) {
            if ($this->fingerprint($provider, $existing->decryptedSecret()) === $fingerprint) {
                throw new ProviderKeyException(
                    'API key ini sudah tersimpan di slot lain.',
                    'KEY_DUPLICATE',
                );
            }
        }

        // Validate against the live/fake provider before persisting.
        $this->verifier->verify($provider, $normalized);

        $usedSlots = $existingKeys->pluck('slot')->all();
        $slot = $this->nextAvailableSlot($usedSlots, $max);

        return UserApiKey::query()->create([
            'user_id' => $user->id,
            'provider' => $provider,
            'slot' => $slot,
            'label' => $label !== null && trim($label) !== '' ? trim($label) : "Slot #{$slot}",
            'secret_encrypted' => Crypt::encryptString((string) json_encode($normalized)),
            'secret_hint' => $this->makeHint($provider, $normalized),
            'status' => ApiKeyStatus::Valid,
        ]);
    }

    /**
     * @param  array<string, string>  $credentials
     */
    public function testCredentials(ApiKeyProvider $provider, array $credentials): void
    {
        $normalized = $this->normalizeCredentials($provider, $credentials);
        $this->verifier->verify($provider, $normalized);
    }

    public function testStoredKey(UserApiKey $apiKey): UserApiKey
    {
        try {
            $this->verifier->verify($apiKey->provider, $apiKey->decryptedSecret());

            $apiKey->forceFill([
                'status' => ApiKeyStatus::Valid,
                'cooldown_until' => null,
                'fail_count' => 0,
                'last_error' => null,
            ])->save();
        } catch (ProviderKeyException $e) {
            $apiKey->forceFill([
                'status' => $e->errorCode === 'KEY_QUOTA' ? ApiKeyStatus::Cooldown : ApiKeyStatus::Invalid,
                'cooldown_until' => $e->errorCode === 'KEY_QUOTA' ? now()->addSeconds((int) config('studio.keys.cooldown_seconds_429', 60)) : null,
                'fail_count' => $apiKey->fail_count + 1,
                'last_error' => $e->getMessage(),
            ])->save();

            throw $e;
        }

        return $apiKey;
    }

    public function delete(UserApiKey $apiKey): void
    {
        $apiKey->delete();
    }

    /**
     * @return array<string, mixed>
     */
    public function toPublicArray(UserApiKey $key): array
    {
        return [
            'id' => $key->id,
            'provider' => $key->provider->value,
            'slot' => $key->slot,
            'label' => $key->label,
            'secret_hint' => $key->secret_hint,
            'status' => $key->status->value,
            'cooldown_until' => $key->cooldown_until?->toIso8601String(),
            'fail_count' => $key->fail_count,
            'last_used_at' => $key->last_used_at?->toIso8601String(),
            'last_error' => $key->last_error,
        ];
    }

    /**
     * @param  array<string, string>  $credentials
     * @return array<string, string>
     */
    private function normalizeCredentials(ApiKeyProvider $provider, array $credentials): array
    {
        if ($provider === ApiKeyProvider::Gemini) {
            return [
                'api_key' => trim($credentials['api_key'] ?? ''),
            ];
        }

        $workerUrl = trim($credentials['worker_url'] ?? '');
        if ($workerUrl !== '') {
            return [
                'worker_url' => $workerUrl,
                'worker_secret' => trim($credentials['worker_secret'] ?? ''),
            ];
        }

        return [
            'account_id' => trim($credentials['account_id'] ?? ''),
            'api_token' => trim($credentials['api_token'] ?? ''),
        ];
    }

    /**
     * @param  array<string, string>  $normalized
     */
    private function fingerprint(ApiKeyProvider $provider, array $normalized): string
    {
        ksort($normalized);

        return hash('sha256', $provider->value.'|'.json_encode($normalized));
    }

    /**
     * @param  array<string, string>  $normalized
     */
    private function makeHint(ApiKeyProvider $provider, array $normalized): string
    {
        $raw = $provider === ApiKeyProvider::Gemini
            ? ($normalized['api_key'] ?? '')
            : (($normalized['api_token'] ?? '') !== '' ? $normalized['api_token'] : ($normalized['worker_url'] ?? ''));

        if (strlen($raw) <= 8) {
            return '••••'.substr($raw, -2);
        }

        return substr($raw, 0, 4).'…'.substr($raw, -4);
    }

    /**
     * @param  list<int>  $usedSlots
     */
    private function nextAvailableSlot(array $usedSlots, int $max): int
    {
        for ($slot = 1; $slot <= $max; $slot++) {
            if (! in_array($slot, $usedSlots, true)) {
                return $slot;
            }
        }

        throw new ProviderKeyException('Tidak ada slot tersisa.', 'KEY_LIMIT_REACHED');
    }
}
