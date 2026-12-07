<?php

declare(strict_types=1);

namespace App\Providers\Ai;

use App\Exceptions\ProviderKeyException;
use App\Providers\Ai\Contracts\VideoProvider;
use App\Providers\Ai\Dto\VideoStatus;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

final class KieVideoProvider implements VideoProvider
{
    public function submit(string $imageUrl, string $promptEn, string $model, int $seconds, string $aspect): string
    {
        $apiKey = trim((string) config('services.kie.api_key', ''));
        if ($apiKey === '') {
            throw new ProviderKeyException('Layanan Image-to-Video sedang tidak tersedia.', 'PROVIDER_UNAVAILABLE', false, 503);
        }

        $baseUrl = rtrim((string) config('services.kie.base_url', 'https://api.kie.ai'), '/');

        try {
            // TODO(verify): Sesuaikan payload endpoint Image-to-Video Kie.ai dengan dokumentasi resmi terbaru.
            $response = Http::timeout(30)
                ->withToken($apiKey)
                ->post("{$baseUrl}/v1/videos/generate", [
                    'model' => $model,
                    'image_url' => $imageUrl !== '' ? $imageUrl : null,
                    'prompt' => $promptEn,
                    'duration' => $seconds,
                    'aspect_ratio' => $aspect,
                ]);
        } catch (ConnectionException) {
            throw new ProviderKeyException('Koneksi ke provider Video AI terputus.', 'PROVIDER_UNREACHABLE', true, 503);
        }

        if ($response->failed()) {
            throw new ProviderKeyException('Provider Video AI menolak permintaan generate.', 'PROVIDER_ERROR', true, 502);
        }

        $taskId = (string) ($response->json('data.task_id') ?? $response->json('task_id') ?? '');
        if ($taskId === '') {
            throw new ProviderKeyException('Provider Video AI tidak mengembalikan task ID.', 'PROVIDER_ERROR', true, 502);
        }

        return $taskId;
    }

    public function poll(string $taskId): VideoStatus
    {
        $apiKey = trim((string) config('services.kie.api_key', ''));
        $baseUrl = rtrim((string) config('services.kie.base_url', 'https://api.kie.ai'), '/');

        try {
            $response = Http::timeout(20)
                ->withToken($apiKey)
                ->get("{$baseUrl}/v1/videos/tasks/{$taskId}");
        } catch (ConnectionException) {
            return new VideoStatus('running');
        }

        if ($response->failed()) {
            return new VideoStatus('failed', errorMessage: 'Gagal memeriksa status tugas video.');
        }

        $state = strtolower((string) ($response->json('data.status') ?? $response->json('status') ?? 'running'));
        if (in_array($state, ['succeeded', 'completed', 'done'], true)) {
            $videoUrl = (string) ($response->json('data.video_url') ?? $response->json('video_url') ?? '');

            return $videoUrl !== ''
                ? new VideoStatus('succeeded', videoUrl: $videoUrl)
                : new VideoStatus('failed', errorMessage: 'URL video kosong dari provider.');
        }

        if (in_array($state, ['failed', 'error', 'cancelled'], true)) {
            return new VideoStatus(
                'failed',
                errorMessage: (string) ($response->json('data.error') ?? 'Proses Image-to-Video gagal di provider.'),
            );
        }

        return new VideoStatus($state === 'queued' ? 'queued' : 'running');
    }
}
