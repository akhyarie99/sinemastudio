<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\AssetKind;
use App\Enums\AssetSource;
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
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

final class PollVideoJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public function __construct(
        public readonly int $generationJobId,
        public readonly string $taskId,
        public readonly int $pollCount = 0,
    ) {
        $this->onQueue('ai-video');
    }

    public function handle(
        VideoProvider $videoProvider,
        AssetService $assetService,
        CreditService $creditService,
    ): void {
        $job = GenerationJob::query()->findOrFail($this->generationJobId);
        if (in_array($job->status, [GenerationJobStatus::Succeeded, GenerationJobStatus::Refunded, GenerationJobStatus::Cancelled], true)) {
            return;
        }

        $shot = Shot::query()->with('scene.project')->findOrFail((int) ($job->payload['shot_id'] ?? $job->target_id));

        try {
            $status = $videoProvider->poll($this->taskId);

            if ($status->state === 'succeeded' && $status->videoUrl !== null) {
                $resp = Http::timeout(60)->get($status->videoUrl);
                if ($resp->failed() || $resp->body() === '') {
                    throw new RuntimeException('Gagal mengunduh klip video hasil generate.');
                }

                $user = $job->user()->firstOrFail();
                $asset = $assetService->storeBytes(
                    user: $user,
                    bytes: $resp->body(),
                    kind: AssetKind::Video,
                    source: AssetSource::Kie,
                    mime: 'video/mp4',
                    extension: 'mp4',
                    project: $shot->scene->project,
                    durationMs: ((int) ($job->payload['duration'] ?? 5)) * 1000,
                );

                $shot->forceFill([
                    'video_asset_id' => $asset->id,
                    'video_status' => 'ready',
                    'last_error' => null,
                ])->save();

                $job->forceFill([
                    'status' => GenerationJobStatus::Succeeded,
                    'result' => [
                        'task_id' => $this->taskId,
                        'asset_uuid' => $asset->uuid,
                    ],
                    'finished_at' => now(),
                ])->save();

                return;
            }

            if ($status->state === 'failed') {
                throw new RuntimeException($status->errorMessage ?? 'Generate video gagal di provider.');
            }

            // Timeout after 10 minutes (120 polls x 5s)
            if ($this->pollCount >= 120) {
                throw new RuntimeException('Generate video melebihi batas waktu 10 menit.');
            }

            self::dispatch($job->id, $this->taskId, $this->pollCount + 1)->delay(now()->addSeconds(5));
        } catch (Throwable $e) {
            $user = $job->user()->firstOrFail();
            if ($job->credit_cost > 0) {
                $creditService->refund(
                    user: $user,
                    amount: $job->credit_cost,
                    idempotencyKey: "refund:job:{$job->id}",
                    refType: 'generation_job',
                    refId: $job->id,
                    note: 'Refund otomatis gagal/timeout Image-to-Video',
                );
            }

            $shot->forceFill([
                'video_status' => 'failed',
                'last_error' => $e->getMessage(),
            ])->save();

            $job->forceFill([
                'status' => GenerationJobStatus::Refunded,
                'error_code' => 'VIDEO_POLL_FAILED',
                'error_message' => $e->getMessage(),
                'finished_at' => now(),
            ])->save();
        }
    }
}
