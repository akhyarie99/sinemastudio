<?php

declare(strict_types=1);

namespace App\Services\Keys;

use App\Enums\ApiKeyProvider;
use App\Exceptions\ProviderKeyException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

final class ApiKeyVerifier
{
    /**
     * Validate credentials by calling the provider's real endpoint.
     *
     * @param  array<string, string>  $credentials
     */
    public function verify(ApiKeyProvider $provider, array $credentials): void
    {
        match ($provider) {
            ApiKeyProvider::Gemini => $this->verifyGemini($credentials),
            ApiKeyProvider::Cloudflare => $this->verifyCloudflare($credentials),
        };
    }

    /**
     * @param  array<string, string>  $credentials
     */
    private function verifyGemini(array $credentials): void
    {
        $apiKey = trim($credentials['api_key'] ?? '');
        if ($apiKey === '') {
            throw new ProviderKeyException('API key Gemini wajib diisi.', 'KEY_EMPTY');
        }

        $baseUrl = rtrim((string) config('studio.providers.gemini_base_url'), '/');

        try {
            $response = Http::timeout(15)->get("{$baseUrl}/models", [
                'key' => $apiKey,
            ]);
        } catch (ConnectionException) {
            throw new ProviderKeyException(
                'Gagal terhubung ke Google Gemini. Periksa koneksi internet dan coba lagi.',
                'PROVIDER_UNREACHABLE',
                retryable: true,
                statusCode: 503,
            );
        }

        if ($response->status() === 429) {
            throw new ProviderKeyException(
                'Kuota API key Gemini sedang penuh (429). Coba lagi sebentar atau gunakan key lain.',
                'KEY_QUOTA',
                retryable: true,
                statusCode: 422,
            );
        }

        if ($response->failed()) {
            throw new ProviderKeyException(
                'API key Gemini tidak valid atau belum aktif di Google AI Studio.',
                'KEY_INVALID',
                retryable: false,
                statusCode: 422,
            );
        }
    }

    /**
     * @param  array<string, string>  $credentials
     */
    private function verifyCloudflare(array $credentials): void
    {
        $workerUrl = trim($credentials['worker_url'] ?? '');
        if ($workerUrl !== '') {
            $this->verifyCustomWorker($workerUrl, trim($credentials['worker_secret'] ?? ''));

            return;
        }

        $accountId = trim($credentials['account_id'] ?? '');
        $apiToken = trim($credentials['api_token'] ?? '');

        if ($accountId === '' || $apiToken === '') {
            throw new ProviderKeyException('Account ID dan API Token Cloudflare wajib diisi.', 'KEY_EMPTY');
        }

        $baseUrl = rtrim((string) config('studio.providers.cloudflare_base_url'), '/');

        try {
            // TODO(verify): Konfirmasi endpoint uji minimal Cloudflare Workers AI FLUX pada akun produksi.
            $response = Http::timeout(20)
                ->withToken($apiToken)
                ->post("{$baseUrl}/accounts/{$accountId}/ai/run/@cf/black-forest-labs/flux-1-schnell", [
                    'prompt' => 'minimal geometric dot',
                    'steps' => 1,
                ]);
        } catch (ConnectionException) {
            throw new ProviderKeyException(
                'Gagal terhubung ke Cloudflare Workers AI. Coba lagi beberapa saat.',
                'PROVIDER_UNREACHABLE',
                retryable: true,
                statusCode: 503,
            );
        }

        if ($response->status() === 429) {
            throw new ProviderKeyException(
                'Kuota Cloudflare Workers AI sedang penuh (429). Silakan coba key lain.',
                'KEY_QUOTA',
                retryable: true,
                statusCode: 422,
            );
        }

        if ($response->failed()) {
            throw new ProviderKeyException(
                'Account ID atau API Token Cloudflare tidak valid atau tidak memiliki izin Workers AI.',
                'KEY_INVALID',
                retryable: false,
                statusCode: 422,
            );
        }
    }

    private function verifyCustomWorker(string $workerUrl, string $workerSecret): void
    {
        try {
            $request = Http::timeout(15);
            if ($workerSecret !== '') {
                $request = $request->withToken($workerSecret);
            }

            $response = $request->post($workerUrl, [
                'prompt' => 'minimal geometric dot',
                'test' => true,
            ]);
        } catch (ConnectionException) {
            throw new ProviderKeyException(
                'Gagal terhubung ke URL Worker kustom Anda.',
                'PROVIDER_UNREACHABLE',
                retryable: true,
                statusCode: 503,
            );
        }

        if ($response->failed()) {
            throw new ProviderKeyException(
                'Worker kustom menolak koneksi uji. Periksa URL dan secret Anda.',
                'KEY_INVALID',
                retryable: false,
                statusCode: 422,
            );
        }
    }
}
