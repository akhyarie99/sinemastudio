<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\GenerationJobStatus;
use App\Models\GenerationJob;
use App\Models\Shot;
use App\Providers\Ai\Contracts\VideoProvider;
use App\Services\Credits\CreditService;
use App\Services\Studio\AssetService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

final class GenerateVideoJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public function __construct(
        public readonly int $generationJobId,
    ) {
        $this->onQueue('ai-video');
    }

    public function handle(
        VideoProvider $videoProvider,
        AssetService $assetService,
        CreditService $creditService,
    ): void {
        $job = GenerationJob::query()->findOrFail($this->generationJobId);
        $job->forceFill([
            'status' => GenerationJobStatus::Running,
            'attempts' => $job->attempts + 1,
            'started_at' => now(),
        ])->save();

        $shot = Shot::query()->with(['imageAsset', 'userAsset'])->findOrFail((int) ($job->payload['shot_id'] ?? $job->target_id));

        try {
            $imgAsset = $shot->userAsset ?? $shot->imageAsset;
            $imageUrl = $imgAsset !== null ? $assetService->signedUrl($imgAsset, true) : '';
            $promptEn = (string) ($job->payload['prompt'] ?? $shot->video_prompt ?? $shot->image_prompt_en ?? $shot->image_prompt);
            $model = (string) ($job->payload['provider_model'] ?? 'bytedance-v1-pro-fast');
            $seconds = (int) ($job->payload['duration'] ?? 5);
            $aspect = (string) ($job->payload['aspect'] ?? '16:9');

            $taskId = $videoProvider->submit($imageUrl, $promptEn, $model, $seconds, $aspect);

            $job->forceFill([
                'result' => ['task_id' => $taskId],
            ])->save();

            PollVideoJob::dispatch($job->id, $taskId, 0)->delay(now()->addSeconds(5));
        } catch (Throwable $e) {
            $user = $job->user()->firstOrFail();
            if ($job->credit_cost > 0) {
                $creditService->refund(
                    user: $user,
                    amount: $job->credit_cost,
                    idempotencyKey: "refund:job:{$job->id}",
                    refType: 'generation_job',
                    refId: $job->id,
                    note: 'Refund otomatis gagal Image-to-Video',
                );
            }

            $shot->forceFill([
                'video_status' => 'failed',
                'last_error' => $e->getMessage(),
            ])->save();

            $job->forceFill([
                'status' => GenerationJobStatus::Refunded,
                'error_code' => 'VIDEO_SUBMIT_FAILED',
                'error_message' => $e->getMessage(),
                'finished_at' => now(),
            ])->save();
        }
    }
}
