<?php

declare(strict_types=1);

namespace App\Domain\Music\Settings;

use App\Models\MusicBlocklistTerm;
use App\Models\MusicStylePreset;
use App\Models\SiteSetting;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class MusicSettingsService
{
    public const SETTING_KEY = 'music_mugen';

    /**
     * @return array<string, mixed>
     */
    public function raw(): array
    {
        try {
            if (! Schema::hasTable('site_settings')) {
                return [];
            }
            $stored = SiteSetting::getValue(self::SETTING_KEY, []);

            return is_array($stored) ? $stored : [];
        } catch (Throwable) {
            return [];
        }
    }

    public function getBaseUrl(): string
    {
        $raw = $this->raw();
        $url = trim((string) ($raw['base_url'] ?? ''));

        return rtrim($url !== '' ? $url : (string) config('music.mugen.base_url', 'https://mugen.dinogreen.id'), '/');
    }

    public function getApiKey(): string
    {
        $raw = $this->raw();
        $encrypted = trim((string) ($raw['api_key_encrypted'] ?? ''));
        if ($encrypted !== '') {
            try {
                $decrypted = trim(Crypt::decryptString($encrypted));
                if ($decrypted !== '') {
                    return $decrypted;
                }
            } catch (Throwable) {
                // Fallback to env if cipher/APP_KEY changed
            }
        }

        return trim((string) config('music.mugen.api_key', ''));
    }

    public function hasApiKey(): bool
    {
        return $this->getApiKey() !== '';
    }

    public function maskedApiKey(): string
    {
        $key = $this->getApiKey();
        if ($key === '') {
            return '';
        }
        if (strlen($key) <= 10) {
            return str_repeat('*', strlen($key));
        }

        return substr($key, 0, 8).'...'.substr($key, -4);
    }

    public function isEnabled(): bool
    {
        $raw = $this->raw();
        if (array_key_exists('enabled', $raw)) {
            return (bool) $raw['enabled'];
        }

        return (bool) config('music.enabled', true);
    }

    public function isPaused(): bool
    {
        $raw = $this->raw();

        return (bool) ($raw['paused'] ?? false);
    }

    public function pauseReason(): ?string
    {
        $raw = $this->raw();
        $reason = trim((string) ($raw['pause_reason'] ?? ''));

        return $reason !== '' ? $reason : null;
    }

    public function maxParallel(): int
    {
        $raw = $this->raw();
        $val = (int) ($raw['max_parallel'] ?? config('music.mugen.max_parallel', 2));

        return max(1, min(2, $val));
    }

    public function creditCost(): int
    {
        $raw = $this->raw();
        $val = (int) ($raw['credit_cost'] ?? config('music.pricing.credit_cost', 2));

        return max(1, $val);
    }

    public function mugenCostPerGenerateIdr(): int
    {
        $raw = $this->raw();
        $val = (int) ($raw['mugen_cost_per_generate_idr'] ?? config('music.pricing.mugen_cost_per_generate_idr', 1500));

        return max(0, $val);
    }

    public function freeTrialEnabled(): bool
    {
        $raw = $this->raw();
        if (array_key_exists('free_trial', $raw)) {
            return (bool) $raw['free_trial'];
        }

        return (bool) config('music.pricing.free_trial', false);
    }

    public function save(array $input): void
    {
        $existing = $this->raw();
        $newKey = trim((string) ($input['api_key'] ?? ''));
        $encryptedKey = $newKey !== ''
            ? Crypt::encryptString($newKey)
            : (string) ($existing['api_key_encrypted'] ?? '');

        $baseUrl = rtrim(trim((string) ($input['base_url'] ?? $existing['base_url'] ?? config('music.mugen.base_url'))), '/');
        if ($baseUrl === '') {
            $baseUrl = 'https://mugen.dinogreen.id';
        }

        SiteSetting::setValue(self::SETTING_KEY, array_merge($existing, [
            'base_url' => $baseUrl,
            'api_key_encrypted' => $encryptedKey,
            'enabled' => (bool) ($input['enabled'] ?? $existing['enabled'] ?? true),
            'paused' => (bool) ($input['paused'] ?? $existing['paused'] ?? false),
            'pause_reason' => isset($input['pause_reason']) ? (string) $input['pause_reason'] : ($existing['pause_reason'] ?? null),
            'max_parallel' => max(1, min(2, (int) ($input['max_parallel'] ?? $existing['max_parallel'] ?? 2))),
            'credit_cost' => max(1, (int) ($input['credit_cost'] ?? $existing['credit_cost'] ?? config('music.pricing.credit_cost', 2))),
            'mugen_cost_per_generate_idr' => max(0, (int) ($input['mugen_cost_per_generate_idr'] ?? $existing['mugen_cost_per_generate_idr'] ?? config('music.pricing.mugen_cost_per_generate_idr', 1500))),
            'free_trial' => (bool) ($input['free_trial'] ?? $existing['free_trial'] ?? false),
            'updated_at' => now()->toIso8601String(),
        ]));
    }

    public function pause(string $reason): void
    {
        $existing = $this->raw();
        SiteSetting::setValue(self::SETTING_KEY, array_merge($existing, [
            'paused' => true,
            'pause_reason' => mb_substr(trim($reason), 0, 240),
            'paused_at' => now()->toIso8601String(),
        ]));
    }

    public function resume(): void
    {
        $existing = $this->raw();
        SiteSetting::setValue(self::SETTING_KEY, array_merge($existing, [
            'paused' => false,
            'pause_reason' => null,
            'paused_at' => null,
        ]));
    }

    /**
     * @param  array<string, mixed>  $quotaPayload
     */
    public function saveQuotaSnapshot(array $quotaPayload): void
    {
        $existing = $this->raw();
        SiteSetting::setValue(self::SETTING_KEY, array_merge($existing, [
            'last_quota' => $quotaPayload,
            'last_quota_checked_at' => now()->toIso8601String(),
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    public function adminSummary(): array
    {
        $raw = $this->raw();

        return [
            'enabled' => $this->isEnabled(),
            'has_api_key' => $this->hasApiKey(),
            'masked_api_key' => $this->maskedApiKey(),
            'base_url' => $this->getBaseUrl(),
            'paused' => $this->isPaused(),
            'pause_reason' => $this->pauseReason(),
            'max_parallel' => $this->maxParallel(),
            'credit_cost' => $this->creditCost(),
            'mugen_cost_per_generate_idr' => $this->mugenCostPerGenerateIdr(),
            'free_trial' => $this->freeTrialEnabled(),
            'last_quota' => is_array($raw['last_quota'] ?? null) ? $raw['last_quota'] : null,
            'last_quota_checked_at' => $raw['last_quota_checked_at'] ?? null,
        ];
    }

    public function ensureDefaultSeedData(): void
    {
        try {
            if (Schema::hasTable('music_style_presets') && MusicStylePreset::query()->count() === 0) {
                foreach ((array) config('music.default_presets', []) as $preset) {
                    MusicStylePreset::query()->create($preset);
                }
            }

            if (Schema::hasTable('music_blocklist_terms') && MusicBlocklistTerm::query()->count() === 0) {
                foreach ((array) config('music.default_blocklist', []) as $term) {
                    MusicBlocklistTerm::query()->create($term);
                }
            }
        } catch (Throwable) {
            // Safely ignore if migrations haven't run yet
        }
    }
}
