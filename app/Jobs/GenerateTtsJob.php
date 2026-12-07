<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\ApiKeyProvider;
use App\Enums\AssetKind;
use App\Enums\AssetSource;
use App\Enums\GenerationJobStatus;
use App\Models\GenerationBatch;
use App\Models\GenerationJob;
use App\Models\Scene;
use App\Models\UserApiKey;
use App\Models\Voice;
use App\Providers\Ai\Contracts\TtsProvider;
use App\Services\Batch\BatchService;
use App\Services\Keys\KeyPool;
use App\Services\Studio\AssetService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

final class GenerateTtsJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 2;

    public function __construct(
        public readonly int $generationJobId,
    ) {
        $this->onQueue('ai-tts');
    }

    public function handle(
        KeyPool $keyPool,
        TtsProvider $ttsProvider,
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

        $scene = Scene::query()->with('project')->findOrFail((int) ($job->payload['scene_id'] ?? $job->target_id));

        try {
            $project = $scene->project;
            $user = $job->user()->firstOrFail();
            $voice = Voice::query()->find($project->voice_id) ?? Voice::query()->firstOrFail();
            $styleNote = trim(implode('. ', array_filter([$project->voice_style_note, $scene->emotion_note])));

            $audio = $keyPool->runWithRotation(
                $user,
                ApiKeyProvider::Gemini,
                function (UserApiKey $key) use ($ttsProvider, $scene, $voice, $styleNote, $project, $job) {
                    $job->forceFill(['api_key_id' => $key->id])->save();

                    return $ttsProvider->synthesize(
                        $scene->narration,
                        $voice,
                        $styleNote !== '' ? $styleNote : null,
                        $project->language_code,
                        $key,
                    );
                },
            );

            $asset = $assetService->storeBytes(
                user: $user,
                bytes: $audio->bytes,
                kind: AssetKind::Audio,
                source: AssetSource::Tts,
                mime: $audio->mime,
                extension: $audio->extension,
                project: $project,
                durationMs: $audio->durationMs,
            );

            $scene->forceFill([
                'voice_asset_id' => $asset->id,
                'voice_duration_ms' => $audio->durationMs,
                'voice_status' => 'ready',
                'last_error' => null,
            ])->save();

            $job->forceFill([
                'status' => GenerationJobStatus::Succeeded,
                'result' => [
                    'asset_uuid' => $asset->uuid,
                    'duration_ms' => $audio->durationMs,
                ],
                'finished_at' => now(),
            ])->save();

            $batchService->recordJobCompletion($job->batch_id, true);
        } catch (Throwable $e) {
            $scene->forceFill([
                'voice_status' => 'failed',
                'last_error' => $e->getMessage(),
            ])->save();

            $job->forceFill([
                'status' => GenerationJobStatus::Failed,
                'error_code' => 'TTS_FAILED',
                'error_message' => $e->getMessage(),
                'finished_at' => now(),
            ])->save();

            $batchService->recordJobCompletion($job->batch_id, false);
        }
    }
}
