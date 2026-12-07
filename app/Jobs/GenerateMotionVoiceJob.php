<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\ApiKeyProvider;
use App\Enums\AssetKind;
use App\Enums\AssetSource;
use App\Enums\GenerationJobStatus;
use App\Models\GenerationJob;
use App\Models\MotionPlan;
use App\Models\Project;
use App\Models\UserApiKey;
use App\Models\Voice;
use App\Providers\Ai\Contracts\TtsProvider;
use App\Services\Keys\KeyPool;
use App\Services\Motion\MotionPlanSanitizer;
use App\Services\Studio\AssetService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

final class GenerateMotionVoiceJob implements ShouldQueue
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
        MotionPlanSanitizer $sanitizer,
    ): void {
        $job = GenerationJob::query()->findOrFail($this->generationJobId);
        $job->forceFill([
            'status' => GenerationJobStatus::Running,
            'attempts' => $job->attempts + 1,
            'started_at' => now(),
        ])->save();

        try {
            $project = Project::query()->findOrFail($job->project_id);
            $user = $job->user()->firstOrFail();
            $voice = Voice::query()->findOrFail((int) ($job->payload['voice_id'] ?? 0));
            $scriptText = (string) ($job->payload['script_text'] ?? '');
            $styleNote = isset($job->payload['style_note']) ? (string) $job->payload['style_note'] : null;

            $audio = $keyPool->runWithRotation(
                $user,
                ApiKeyProvider::Gemini,
                function (UserApiKey $key) use ($ttsProvider, $scriptText, $voice, $styleNote, $project, $job) {
                    $job->forceFill(['api_key_id' => $key->id])->save();

                    return $ttsProvider->synthesize($scriptText, $voice, $styleNote, $project->language_code, $key);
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

            $existingPlan = MotionPlan::query()->where('project_id', $project->id)->first();
            $planData = $existingPlan !== null ? $existingPlan->plan : [
                'version' => 1,
                'style' => $project->motionStyle !== null ? $project->motionStyle->renderer : 'stickman',
                'orientation' => $project->aspect_ratio,
                'fps' => 30,
                'palette' => ['bg' => '#FFF1D6', 'accent' => '#F59E0B', 'ink' => '#1B1B1B'],
                'scenes' => [],
            ];

            if (! empty($planData['scenes']) && is_array($planData['scenes'])) {
                $planData['scenes'] = $sanitizer->alignScenesToAudio($planData['scenes'], $audio->durationMs);
            }

            MotionPlan::query()->updateOrCreate(
                ['project_id' => $project->id],
                [
                    'plan' => $planData,
                    'audio_asset_id' => $asset->id,
                    'audio_duration_ms' => $audio->durationMs,
                ],
            );

            $project->forceFill([
                'voice_id' => $voice->id,
                'voice_style_note' => $styleNote,
                'render_settings' => array_merge($project->render_settings ?? [], [
                    'motion_script' => $scriptText,
                ]),
            ])->save();

            $job->forceFill([
                'status' => GenerationJobStatus::Succeeded,
                'result' => [
                    'asset_uuid' => $asset->uuid,
                    'audio_url' => $assetService->signedUrl($asset),
                    'duration_ms' => $audio->durationMs,
                    'plan' => ! empty($planData['scenes']) ? $planData : null,
                ],
                'finished_at' => now(),
            ])->save();
        } catch (Throwable $e) {
            $job->forceFill([
                'status' => GenerationJobStatus::Failed,
                'error_code' => 'MOTION_VOICE_FAILED',
                'error_message' => $e->getMessage(),
                'finished_at' => now(),
            ])->save();
        }
    }
}
