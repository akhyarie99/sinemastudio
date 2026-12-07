<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\AssetKind;
use App\Enums\AssetSource;
use App\Enums\GenerationJobStatus;
use App\Models\GenerationJob;
use App\Models\Shot;
use App\Providers\Ai\KieImageProvider;
use App\Services\Batch\BatchService;
use App\Services\Credits\CreditService;
use App\Services\Studio\AssetService;
use App\Services\Studio\PromptTranslatorService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

final class GenerateProImageJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public function __construct(
        public readonly int $generationJobId,
    ) {
        $this->onQueue('ai-image');
    }

    public function handle(
        KieImageProvider $kieImageProvider,
        PromptTranslatorService $translator,
        AssetService $assetService,
        CreditService $creditService,
        BatchService $batchService,
    ): void {
        $job = GenerationJob::query()->findOrFail($this->generationJobId);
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

            $promptEn = $shot->image_prompt_en ?? $shot->image_prompt;
            if (empty($shot->image_prompt_en)) {
                try {
                    $promptEn = $translator->ensureEnglishPrompt($user, $project, $shot, $aspect);
                } catch (Throwable) {
                    $promptEn = $shot->image_prompt;
                }
            }

            $refUrl = null;
            if ($project->character_ref_asset_id !== null) {
                $refAsset = $project->assets()->where('id', $project->character_ref_asset_id)->first();
                if ($refAsset !== null) {
                    $refUrl = $assetService->signedUrl($refAsset, true);
                }
            }

            $image = $kieImageProvider->generate($promptEn, $aspect, $refUrl, null);

            $asset = $assetService->storeBytes(
                user: $user,
                bytes: $image->bytes,
                kind: AssetKind::Image,
                source: AssetSource::Kie,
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
                'result' => ['asset_uuid' => $asset->uuid],
                'finished_at' => now(),
            ])->save();

            $batchService->recordJobCompletion($job->batch_id, true);
        } catch (Throwable $e) {
            $user = $job->user()->firstOrFail();
            if ($job->credit_cost > 0) {
                $creditService->refund(
                    user: $user,
                    amount: $job->credit_cost,
                    idempotencyKey: "refund:job:{$job->id}",
                    refType: 'generation_job',
                    refId: $job->id,
                    note: 'Refund otomatis gagal Gambar Pro',
                );
            }

            $shot->forceFill([
                'image_status' => 'failed',
                'last_error' => $e->getMessage(),
            ])->save();

            $job->forceFill([
                'status' => GenerationJobStatus::Refunded,
                'error_code' => 'PRO_IMAGE_FAILED',
                'error_message' => $e->getMessage(),
                'finished_at' => now(),
            ])->save();

            $batchService->recordJobCompletion($job->batch_id, false);
        }
    }
}
