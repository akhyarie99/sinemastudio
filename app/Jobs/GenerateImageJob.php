<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\ApiKeyProvider;
use App\Enums\AssetKind;
use App\Enums\AssetSource;
use App\Enums\GenerationJobStatus;
use App\Models\GenerationBatch;
use App\Models\GenerationJob;
use App\Models\Shot;
use App\Models\UserApiKey;
use App\Providers\Ai\Contracts\ImageProvider;
use App\Services\Batch\BatchService;
use App\Services\Keys\KeyPool;
use App\Services\Studio\AssetService;
use App\Services\Studio\PromptTranslatorService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

final class GenerateImageJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 2;

    public function __construct(
        public readonly int $generationJobId,
    ) {
        $this->onQueue('ai-image');
    }

    public function handle(
        KeyPool $keyPool,
        ImageProvider $imageProvider,
        PromptTranslatorService $translator,
        AssetService $assetService,
        BatchService $batchService,
    ): void {
        $job = GenerationJob::query()->findOrFail($this->generationJobId);
        if ($job->batch_id !== null) {
            $batch = GenerationBatch::query()->find($job->batch_id);
            if ($batch !== null && $batch->status === 'cancelled') {
                $job->forceFill(['status' => GenerationJobStatus::Cancelled->value, 'finished_at' => now()])->save();

                return;
            }
        }

        $job->forceFill([
            'status' => GenerationJobStatus::Running,
            'attempts' => $job->attempts + 1,
            'started_at' => now(),
        ])->save();

        $shot = Shot::query()->with('scene.project.visualStyle')->findOrFail((int) ($job->payload['shot_id'] ?? $job->target_id));

        try {
            $project = $shot->scene->project;
            $user = $job->user()->firstOrFail();
            $aspect = (string) ($job->payload['aspect'] ?? $project->aspect_ratio);

            $promptEn = $translator->ensureEnglishPrompt($user, $project, $shot, $aspect);

            $image = $keyPool->runWithRotation(
                $user,
                ApiKeyProvider::Cloudflare,
                function (UserApiKey $key) use ($imageProvider, $promptEn, $aspect, $job) {
                    $job->forceFill(['api_key_id' => $key->id])->save();

                    return $imageProvider->generate($promptEn, $aspect, null, $key);
                },
            );

            $asset = $assetService->storeBytes(
                user: $user,
                bytes: $image->bytes,
                kind: AssetKind::Image,
                source: AssetSource::Cloudflare,
                mime: $image->mime,
                extension: $image->extension,
                project: $project,
                width: $image->width,
                height: $image->height,
            );

            $shot->forceFill([
                'image_asset_id' => $asset->id,
                'image_status' => 'ready',
                'last_error' => null,
            ])->save();

            $job->forceFill([
                'status' => GenerationJobStatus::Succeeded,
                'result' => [
                    'asset_uuid' => $asset->uuid,
                    'width' => $image->width,
                    'height' => $image->height,
                ],
                'finished_at' => now(),
            ])->save();

            $batchService->recordJobCompletion($job->batch_id, true);
        } catch (Throwable $e) {
            $shot->forceFill([
                'image_status' => 'failed',
                'last_error' => $e->getMessage(),
            ])->save();

            $job->forceFill([
                'status' => GenerationJobStatus::Failed,
                'error_code' => 'IMAGE_FAILED',
                'error_message' => $e->getMessage(),
                'finished_at' => now(),
            ])->save();

            $batchService->recordJobCompletion($job->batch_id, false);
        }
    }
}
