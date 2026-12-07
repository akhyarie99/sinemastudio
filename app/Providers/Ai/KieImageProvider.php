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

final class KieImageProvider implements ImageProvider
{
    public function generate(string $promptEn, string $aspect, ?string $refImageUrl, ?UserApiKey $key): ImageResult
    {
        $apiKey = trim((string) config('services.kie.api_key', ''));
        if ($apiKey === '') {
            throw new ProviderKeyException('Layanan Gambar Pro sedang tidak tersedia (API key platform belum dikonfigurasi).', 'PROVIDER_UNAVAILABLE', false, 503);
        }

        $baseUrl = rtrim((string) config('services.kie.base_url', 'https://api.kie.ai'), '/');

        try {
            // TODO(verify): Sesuaikan payload dan endpoint Z-Image Kie.ai dengan dokumentasi resmi terbaru.
            $response = Http::timeout(60)
                ->withToken($apiKey)
                ->post("{$baseUrl}/v1/images/generate", array_filter([
                    'model' => 'z-image',
                    'prompt' => $promptEn,
                    'aspect_ratio' => $aspect,
                    'reference_image' => $refImageUrl,
                ], fn ($v): bool => $v !== null));
        } catch (ConnectionException) {
            throw new ProviderKeyException('Koneksi ke provider Gambar Pro terputus.', 'PROVIDER_UNREACHABLE', true, 503);
        }

        if ($response->failed()) {
            throw new ProviderKeyException('Gagal menghasilkan Gambar Pro dari provider.', 'PROVIDER_ERROR', true, 502);
        }

        $rawBytes = '';
        $b64 = (string) ($response->json('data.image_base64') ?? $response->json('image') ?? '');
        if ($b64 !== '') {
            $decoded = base64_decode($b64, true);
            if ($decoded !== false) {
                $rawBytes = $decoded;
            }
        } elseif (! empty($response->json('data.url'))) {
            $imgResp = Http::timeout(30)->get((string) $response->json('data.url'));
            if ($imgResp->successful()) {
                $rawBytes = $imgResp->body();
            }
        }

        if ($rawBytes === '') {
            throw new ProviderKeyException('Provider Gambar Pro tidak mengembalikan gambar valid.', 'AI_EMPTY_IMAGE', true, 502);
        }

        [$targetW, $targetH] = match ($aspect) {
            '9:16' => [720, 1280],
            '1:1' => [1080, 1080],
            '4:5' => [864, 1080],
            '4:3' => [960, 720],
            default => [1280, 720],
        };

        $image = ImageManager::gd()->read($rawBytes)->cover($targetW, $targetH);

        return new ImageResult(
            bytes: (string) $image->toPng(),
            mime: 'image/png',
            width: $targetW,
            height: $targetH,
            extension: 'png',
        );
    }
}
