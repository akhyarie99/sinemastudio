<?php

declare(strict_types=1);

namespace App\Domain\Music\Mugen;

use App\Domain\Music\Settings\MusicSettingsService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

final class MugenClient
{
    public function __construct(
        private readonly MusicSettingsService $settings,
    ) {
    }

    /**
     * GET /api/v1/me
     *
     * @return array<string, mixed>
     */
    public function me(): array
    {
        $res = $this->request('get', '/api/v1/me');

        return $this->decodeJson($res);
    }

    /**
     * POST /api/v1/lyrics/generate
     *
     * @return array<string, mixed>
     */
    public function generateLyrics(string $prompt, ?string $title = null): array
    {
        $payload = array_filter([
            'prompt' => $prompt,
            'title' => $title,
        ], static fn (mixed $v): bool => $v !== null && $v !== '');

        $res = $this->request('post', '/api/v1/lyrics/generate', $payload);

        return $this->decodeJson($res);
    }

    /**
     * POST /api/v1/generate
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function generate(array $payload): array
    {
        $res = $this->request('post', '/api/v1/generate', $payload);

        return $this->decodeJson($res);
    }

    /**
     * GET /api/v1/tasks/{task_id}
     *
     * @return array<string, mixed>
     */
    public function taskStatus(string $taskId): array
    {
        $safeId = rawurlencode($taskId);
        $res = $this->request('get', "/api/v1/tasks/{$safeId}");

        return $this->decodeJson($res);
    }

    /**
     * GET /api/v1/history
     *
     * @return array<string, mixed>
     */
    public function history(int $limit = 20): array
    {
        $res = $this->request('get', '/api/v1/history', ['limit' => max(1, min(100, $limit))]);

        return $this->decodeJson($res);
    }

    /**
     * Download raw MP3 bytes from MuGen file endpoint with strict host verification.
     */
    public function downloadFileBytes(string $fileId, ?string $downloadUrl = null): string
    {
        $apiKey = $this->requireApiKey();
        $baseUrl = $this->settings->getBaseUrl();
        $targetUrl = $baseUrl.'/api/v1/download/'.rawurlencode($fileId);

        if ($downloadUrl !== null && trim($downloadUrl) !== '') {
            $parsedBase = parse_url($baseUrl);
            $parsedTarget = parse_url(trim($downloadUrl));

            if (is_array($parsedTarget) && empty($parsedTarget['host'])) {
                $targetUrl = $baseUrl.'/'.ltrim(trim($downloadUrl), '/');
            } elseif (
                is_array($parsedTarget)
                && is_array($parsedBase)
                && strtolower((string) ($parsedTarget['host'] ?? '')) === strtolower((string) ($parsedBase['host'] ?? ''))
            ) {
                $targetUrl = trim($downloadUrl);
            }
        }

        $timeoutSeconds = max(60, (int) config('music.mugen.download_timeout_seconds', 300));
        $lastException = null;
        $res = null;

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            try {
                $res = Http::connectTimeout(20)
                    ->timeout($timeoutSeconds)
                    ->withHeaders([
                        'Authorization' => 'Bearer '.$apiKey,
                        'X-API-Key' => $apiKey,
                    ])
                    ->get($targetUrl);
                $lastException = null;
                break;
            } catch (ConnectionException $e) {
                $lastException = $e;
                if ($attempt < 2) {
                    usleep(500_000);
                }
            }
        }

        if ($lastException !== null || $res === null) {
            throw new MugenApiException(
                'Koneksi ke server download MuGen gagal: '.($lastException?->getMessage() ?? 'Timeout'),
                statusCode: 0,
                retryable: true,
            );
        }

        $this->throwIfError($res);

        $bytes = $res->body();
        if (strlen($bytes) < 512) {
            throw new MugenApiException('File MP3 dari MuGen kosong atau korup.', statusCode: 502, retryable: true);
        }

        return $bytes;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function request(string $method, string $path, array $data = []): Response
    {
        $apiKey = $this->requireApiKey();
        $url = $this->settings->getBaseUrl().'/'.ltrim($path, '/');

        try {
            $client = Http::timeout((int) config('music.mugen.http_timeout_seconds', 30))
                ->acceptJson()
                ->withHeaders([
                    'Authorization' => 'Bearer '.$apiKey,
                    'X-API-Key' => $apiKey,
                ]);

            $res = match (strtolower($method)) {
                'post' => $client->post($url, $data),
                default => $client->get($url, $data),
            };
        } catch (ConnectionException $e) {
            throw new MugenApiException(
                'Tidak dapat menghubungi MuGen API: '.$e->getMessage(),
                statusCode: 0,
                retryable: true,
            );
        }

        $this->throwIfError($res);

        return $res;
    }

    private function requireApiKey(): string
    {
        $apiKey = $this->settings->getApiKey();
        if ($apiKey === '') {
            throw new MugenApiException(
                'API Key MuGen belum dikonfigurasi oleh admin.',
                statusCode: 401,
                retryable: false,
                pauseDispatcher: true,
                criticalAuthError: true,
            );
        }

        return $apiKey;
    }

    private function throwIfError(Response $res): void
    {
        if ($res->successful()) {
            return;
        }

        $status = $res->status();
        $json = $res->json();
        $msg = is_array($json)
            ? (string) ($json['detail'] ?? $json['message'] ?? $json['error'] ?? '')
            : '';
        if ($msg === '') {
            $msg = 'MuGen API error (HTTP '.$status.')';
        }

        $lower = strtolower($msg);
        $isQuota = str_contains($lower, 'quota')
            || str_contains($lower, 'kuota')
            || str_contains($lower, 'credit')
            || str_contains($lower, 'balance')
            || str_contains($lower, 'saldo')
            || str_contains($lower, 'insufficient')
            || str_contains($lower, 'limit reached');

        if ($status === 401 || $status === 403) {
            throw new MugenApiException(
                $msg,
                statusCode: $status,
                retryable: false,
                pauseDispatcher: true,
                criticalAuthError: true,
            );
        }

        if ($status === 429) {
            throw new MugenApiException(
                $msg,
                statusCode: 429,
                retryable: true,
            );
        }

        if ($status === 400 && $isQuota) {
            throw new MugenApiException(
                $msg,
                statusCode: 400,
                retryable: true,
                pauseDispatcher: true,
                quotaExhausted: true,
            );
        }

        if ($status >= 500) {
            throw new MugenApiException(
                $msg,
                statusCode: $status,
                retryable: true,
            );
        }

        throw new MugenApiException(
            $msg,
            statusCode: $status,
            retryable: false,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJson(Response $res): array
    {
        $decoded = $res->json();

        return is_array($decoded) ? $decoded : [];
    }
}
