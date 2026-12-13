<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\ApiKeyProvider;
use App\Enums\AssetKind;
use App\Enums\AssetSource;
use App\Enums\GenerationJobStatus;
use App\Enums\ProjectStatus;
use App\Models\GenerationJob;
use App\Models\Project;
use App\Models\UserApiKey;
use App\Models\Voice;
use App\Providers\Ai\GeminiProvider;
use App\Services\Keys\KeyPool;
use App\Services\Podcast\PodcastStudioService;
use App\Services\Studio\AssetService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

final class GeneratePodcastAudioJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 2;

    public int $timeout = 900;

    public function __construct(
        public readonly int $generationJobId,
    ) {
        $this->onQueue('ai-tts');
    }

    public function handle(
        KeyPool $keyPool,
        GeminiProvider $geminiProvider,
        AssetService $assetService,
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

            $hostVoice = Voice::query()->findOrFail((int) ($job->payload['host_voice_id'] ?? 0));
            $guestVoice = Voice::query()->findOrFail((int) ($job->payload['guest_voice_id'] ?? 0));

            /** @var list<array{speaker: string, emotion: string, text: string}> $rawTurns */
            $rawTurns = is_array($job->payload['turns'] ?? null) ? $job->payload['turns'] : [];
            $dialogueTurns = [];
            $cleanMeta = [];

            foreach ($rawTurns as $t) {
                if (! is_array($t)) {
                    continue;
                }
                $text = trim((string) ($t['text'] ?? ''));
                if ($text === '') {
                    continue;
                }
                $speaker = ($t['speaker'] ?? 'host') === 'guest' ? 'guest' : 'host';
                $emotion = trim((string) ($t['emotion'] ?? 'santai')) ?: 'santai';

                $dialogueTurns[] = [
                    'speaker' => $speaker,
                    'voice' => $speaker === 'guest' ? $guestVoice : $hostVoice,
                    'text' => $text,
                ];
                $cleanMeta[] = [
                    'speaker' => $speaker,
                    'emotion' => $emotion,
                    'camera_angle' => trim((string) ($t['camera_angle'] ?? '')) ?: ($speaker === 'host' ? 'mcu_host' : 'mcu_guest'),
                    'image_prompt' => trim((string) ($t['image_prompt'] ?? '')),
                    'flow_prompt' => trim((string) ($t['flow_prompt'] ?? '')),
                    'image_asset_uuid' => $t['image_asset_uuid'] ?? null,
                    'video_asset_uuid' => $t['video_asset_uuid'] ?? null,
                    'text' => $text,
                ];
            }

            $synthResult = $keyPool->runWithRotation(
                $user,
                ApiKeyProvider::Gemini,
                function (UserApiKey $key) use ($geminiProvider, $dialogueTurns, $job): array {
                    $job->forceFill(['api_key_id' => $key->id])->save();

                    return $geminiProvider->synthesizeDialogue(
                        $dialogueTurns,
                        $key,
                        function (int $current, int $total) use ($job): void {
                            $pct = (int) round(($current / max(1, $total)) * 100);
                            $job->forceFill([
                                'result' => [
                                    'progress_text' => "Menyintesis dialog {$current} dari {$total} ({$pct}%)...",
                                ],
                            ])->save();
                        },
                    );
                },
            );

            $audio = $synthResult['audio'];
            $timings = $synthResult['timings'];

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

            $timedTurns = [];
            foreach ($cleanMeta as $idx => $meta) {
                $timing = $timings[$idx] ?? ['start_ms' => 0, 'end_ms' => 1500];
                $timedTurns[] = [
                    'speaker' => $meta['speaker'],
                    'emotion' => $meta['emotion'],
                    'camera_angle' => $meta['camera_angle'],
                    'image_prompt' => $meta['image_prompt'],
                    'flow_prompt' => $meta['flow_prompt'],
                    'image_asset_uuid' => $meta['image_asset_uuid'],
                    'video_asset_uuid' => $meta['video_asset_uuid'],
                    'text' => $meta['text'],
                    'start_ms' => (int) $timing['start_ms'],
                    'end_ms' => (int) $timing['end_ms'],
                ];
            }

            $existingState = is_array($project->render_settings['podcast_state'] ?? null)
                ? $project->render_settings['podcast_state']
                : [];

            $nextState = PodcastStudioService::defaultState(array_merge($existingState, [
                'host_voice_id' => $hostVoice->id,
                'guest_voice_id' => $guestVoice->id,
                'turns' => $timedTurns,
            ]));

            $project->forceFill([
                'voice_id' => $hostVoice->id,
                'status' => ProjectStatus::Rendered,
                'progress_pct' => 100,
                'render_settings' => array_merge($project->render_settings ?? [], [
                    'podcast_state' => $nextState,
                    'podcast_audio_asset_id' => $asset->id,
                    'podcast_audio_asset_uuid' => $asset->uuid,
                    'podcast_audio_duration_ms' => $audio->durationMs,
                ]),
            ])->save();

            $audioUrl = $assetService->signedUrl($asset);

            $job->forceFill([
                'status' => GenerationJobStatus::Succeeded,
                'result' => [
                    'asset_uuid' => $asset->uuid,
                    'audio_url' => $audioUrl,
                    'duration_ms' => $audio->durationMs,
                    'turns' => $timedTurns,
                ],
                'finished_at' => now(),
            ])->save();
        } catch (Throwable $e) {
            $job->forceFill([
                'status' => GenerationJobStatus::Failed,
                'error_code' => 'PODCAST_AUDIO_FAILED',
                'error_message' => $e->getMessage(),
                'finished_at' => now(),
            ])->save();
        }
    }
}
