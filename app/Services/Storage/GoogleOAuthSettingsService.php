<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Models\SiteSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class GoogleOAuthSettingsService
{
    public const SETTING_KEY = 'google_oauth';

    public static function applyConfig(): void
    {
        try {
            if (! Schema::hasTable('site_settings')) {
                return;
            }
            $stored = SiteSetting::getValue(self::SETTING_KEY, null);
            if (! is_array($stored)) {
                return;
            }

            $clientId = trim((string) ($stored['client_id'] ?? ''));
            $encSecret = trim((string) ($stored['client_secret_encrypted'] ?? ''));
            $secret = '';
            if ($encSecret !== '') {
                $secret = trim(Crypt::decryptString($encSecret));
            }

            if ($clientId !== '' && $secret !== '') {
                config([
                    'services.google.client_id' => $clientId,
                    'services.google.client_secret' => $secret,
                ]);
            }

            $redirectUri = trim((string) ($stored['redirect_uri'] ?? ''));
            if ($redirectUri !== '') {
                config(['services.google.redirect' => $redirectUri]);
            }

            $driveRedirect = trim((string) ($stored['drive_redirect_uri'] ?? ''));
            if ($driveRedirect !== '') {
                config(['services.google.drive_redirect' => $driveRedirect]);
            }

            $youtubeRedirect = trim((string) ($stored['youtube_redirect_uri'] ?? ''));
            if ($youtubeRedirect !== '') {
                config(['services.google.youtube_redirect' => $youtubeRedirect]);
            }
        } catch (Throwable) {
            // Safely ignore during early artisan/test bootstrap or invalid APP_KEY
        }
    }

    public function save(
        string $clientId,
        ?string $plainSecret,
        ?string $redirectUri,
        ?string $driveRedirectUri,
        ?string $youtubeRedirectUri = null,
    ): void {
        $existing = SiteSetting::getValue(self::SETTING_KEY, []);
        $existingArr = is_array($existing) ? $existing : [];

        $secretTrimmed = trim((string) $plainSecret);
        $encSecret = $secretTrimmed !== ''
            ? Crypt::encryptString($secretTrimmed)
            : (string) ($existingArr['client_secret_encrypted'] ?? '');

        if ($encSecret === '') {
            $envSecret = trim((string) config('services.google.client_secret', ''));
            if ($envSecret !== '') {
                $encSecret = Crypt::encryptString($envSecret);
            }
        }

        SiteSetting::setValue(self::SETTING_KEY, [
            'client_id' => trim($clientId),
            'client_secret_encrypted' => $encSecret,
            'redirect_uri' => trim((string) $redirectUri),
            'drive_redirect_uri' => trim((string) $driveRedirectUri),
            'youtube_redirect_uri' => trim((string) $youtubeRedirectUri),
            'updated_at' => now()->toIso8601String(),
        ]);

        self::applyConfig();
    }

    public function clear(): void
    {
        SiteSetting::query()->where('key', self::SETTING_KEY)->delete();
        cache()->forget('site_setting:'.self::SETTING_KEY);

        config([
            'services.google.client_id' => env('GOOGLE_CLIENT_ID'),
            'services.google.client_secret' => env('GOOGLE_CLIENT_SECRET'),
            'services.google.redirect' => env('GOOGLE_REDIRECT_URI'),
            'services.google.drive_redirect' => env('GOOGLE_DRIVE_REDIRECT_URI'),
            'services.google.youtube_redirect' => env('GOOGLE_YOUTUBE_REDIRECT_URI'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function maskedStatus(Request $request): array
    {
        self::applyConfig();

        $stored = Schema::hasTable('site_settings') ? SiteSetting::getValue(self::SETTING_KEY, null) : null;
        $hasDb = is_array($stored) && ! empty($stored['client_id']) && ! empty($stored['client_secret_encrypted']);

        $clientId = trim((string) config('services.google.client_id', ''));
        $clientSecret = trim((string) config('services.google.client_secret', ''));
        $configured = $clientId !== '' && $clientSecret !== '';

        $origin = rtrim($request->getSchemeAndHttpHost(), '/');
        $suggestedLogin = "{$origin}/auth/google/callback";
        $suggestedDrive = "{$origin}/auth/google-drive/callback";
        $suggestedYoutube = "{$origin}/auth/youtube/callback";

        $hint = '';
        if ($clientSecret !== '') {
            $len = strlen($clientSecret);
            $hint = $len > 8
                ? substr($clientSecret, 0, 4).str_repeat('•', 8).substr($clientSecret, -4)
                : str_repeat('•', $len);
        }

        return [
            'configured' => $configured,
            'source' => $hasDb ? 'admin_panel' : ($configured ? 'env' : 'none'),
            'client_id' => $clientId,
            'has_secret' => $clientSecret !== '',
            'client_secret_hint' => $hint,
            'redirect_uri' => trim((string) config('services.google.redirect', '')) ?: $suggestedLogin,
            'drive_redirect_uri' => trim((string) config('services.google.drive_redirect', '')) ?: $suggestedDrive,
            'youtube_redirect_uri' => trim((string) config('services.google.youtube_redirect', '')) ?: $suggestedYoutube,
            'suggested_login_redirect' => $suggestedLogin,
            'suggested_drive_redirect' => $suggestedDrive,
            'suggested_youtube_redirect' => $suggestedYoutube,
        ];
    }
}
