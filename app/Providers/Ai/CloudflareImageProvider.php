<?php

declare(strict_types=1);

namespace App\Providers\Ai;

use App\Exceptions\ProviderKeyException;
use App\Models\UserApiKey;
use App\Providers\Ai\Contracts\ImageProvider;
use App\Providers\Ai\Dto\ImageResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Intervention\Image\ImageManager;

final class CloudflareImageProvider implements ImageProvider
{
    public function generate(string $promptEn, string $aspect, ?string $refImageUrl, ?UserApiKey $key): ImageResult
    {
        if ($key === null) {
            throw new ProviderKeyException('API key Cloudflare tidak ditemukan.', 'NO_VALID_KEY');
        }

        $secret = $key->decryptedSecret();
        $workerUrl = trim($secret['worker_url'] ?? '');

        if ($workerUrl !== '') {
            $rawBytes = $this->callCustomWorker($workerUrl, trim($secret['worker_secret'] ?? ''), $promptEn);
        } else {
            $accountId = trim($secret['account_id'] ?? '');
            $apiToken = trim($secret['api_token'] ?? '');
            if ($accountId === '' || $apiToken === '') {
                throw new ProviderKeyException('Kredensial Cloudflare tidak lengkap.', 'KEY_INVALID');
            }
            $rawBytes = $this->callWorkersAi($accountId, $apiToken, $promptEn);
        }

        [$targetW, $targetH] = $this->dimensionsForAspect($aspect);

        $image = ImageManager::gd()->read($rawBytes)->cover($targetW, $targetH);
        $pngBytes = (string) $image->toPng();

        return new ImageResult(
            bytes: $pngBytes,
            mime: 'image/png',
            width: $targetW,
            height: $targetH,
            extension: 'png',
        );
    }

    private function callWorkersAi(string $accountId, string $apiToken, string $promptEn): string
    {
        $baseUrl = rtrim((string) config('studio.providers.cloudflare_base_url'), '/');

        try {
            // TODO(verify): Konfirmasi parameter model FLUX Workers AI terbaru saat rilis produksi.
            $response = Http::timeout(60)
                ->withToken($apiToken)
                ->post("{$baseUrl}/accounts/{$accountId}/ai/run/@cf/black-forest-labs/flux-1-schnell", [
                    'prompt' => $promptEn,
                    'steps' => 4,
                ]);
        } catch (ConnectionException) {
            throw new ProviderKeyException(
                'Koneksi ke Cloudflare Workers AI terputus. Mencoba ulang…',
                'PROVIDER_UNREACHABLE',
                retryable: true,
                statusCode: 503,
            );
        }

        $this->throwIfError($response->status());

        $b64 = (string) ($response->json('result.image') ?? '');
        if ($b64 !== '') {
            $decoded = base64_decode($b64, true);
            if ($decoded !== false && $decoded !== '') {
                return $decoded;
            }
        }

        $body = $response->body();
        if ($body !== '' && ! str_starts_with(ltrim($body), '{')) {
            return $body;
        }

        throw new ProviderKeyException('Cloudflare tidak mengembalikan gambar yang valid.', 'AI_EMPTY_IMAGE', true, 502);
    }

    private function callCustomWorker(string $workerUrl, string $workerSecret, string $promptEn): string
    {
        try {
            $req = Http::timeout(60);
            if ($workerSecret !== '') {
                $req = $req->withToken($workerSecret);
            }
            $response = $req->post($workerUrl, ['prompt' => $promptEn]);
        } catch (ConnectionException) {
            throw new ProviderKeyException('Worker kustom tidak dapat dihubungi.', 'PROVIDER_UNREACHABLE', true, 503);
        }

        $this->throwIfError($response->status());

        $b64 = (string) ($response->json('result.image') ?? $response->json('image') ?? '');
        if ($b64 !== '') {
            $decoded = base64_decode($b64, true);
            if ($decoded !== false && $decoded !== '') {
                return $decoded;
            }
        }

        $body = $response->body();
        if ($body !== '') {
            return $body;
        }

        throw new ProviderKeyException('Worker kustom tidak mengembalikan gambar.', 'AI_EMPTY_IMAGE', true, 502);
    }

    private function throwIfError(int $status): void
    {
        if ($status < 400) {
            return;
        }

        if ($status === 429) {
            throw new ProviderKeyException(
                'Kuota key Cloudflare habis sementara, mencoba key berikutnya…',
                'KEY_QUOTA',
                retryable: true,
                statusCode: 429,
            );
        }

        if (in_array($status, [401, 403], true)) {
            throw new ProviderKeyException(
                'Token Cloudflare tidak valid atau ditolak.',
                'KEY_INVALID',
                retryable: false,
                statusCode: 422,
            );
        }

        throw new ProviderKeyException(
            'Layanan gambar Cloudflare sedang mengalami gangguan.',
            'PROVIDER_ERROR',
            retryable: true,
            statusCode: 502,
        );
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function dimensionsForAspect(string $aspect): array
    {
        return match ($aspect) {
            '9:16' => [720, 1280],
            '1:1' => [1080, 1080],
            '4:5' => [864, 1080],
            '4:3' => [960, 720],
            default => [1280, 720],
        };
    }
}
