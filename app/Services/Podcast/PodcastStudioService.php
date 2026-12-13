<?php

declare(strict_types=1);

namespace App\Services\Podcast;

use App\Enums\ApiKeyProvider;
use App\Enums\GenerationJobStatus;
use App\Enums\GenerationJobType;
use App\Exceptions\ProviderKeyException;
use App\Jobs\GeneratePodcastAudioJob;
use App\Jobs\GeneratePodcastScriptJob;
use App\Models\GenerationJob;
use App\Models\Project;
use App\Models\User;
use App\Models\Voice;
use App\Services\Keys\KeyPool;
use Illuminate\Support\Str;

final class PodcastStudioService
{
    public function __construct(
        private readonly KeyPool $keyPool,
    ) {
    }

    /**
     * Build a normalized podcast studio state merged with sensible defaults.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function defaultState(?array $overrides = null): array
    {
        $dimasId = Voice::query()->where('slug', 'dimas')->value('id') ?? Voice::query()->value('id');
        $nadiaId = Voice::query()->where('slug', 'nadia')->value('id') ?? $dimasId;

        $defaults = [
            'visual_mode' => '2d_avatar',
            'podcast_style' => 'ngobrol_santai',
            'backdrop_theme' => 'warm_studio',
            'host_name' => 'Dimas',
            'guest_name' => 'Nadia',
            'host_dna' => '30-year-old Indonesian male podcast host, warm confident expression, wearing dark navy polo shirt and sleek studio headphones',
            'guest_dna' => '28-year-old Indonesian female guest, calm friendly smile, wearing sage pastel hijab and cream tailored blazer',
            'studio_dna' => 'cozy warm wood podcast studio with acoustic wall panels, wooden desk, two broadcast condenser microphones, soft golden key light',
            'host_ref_asset_uuid' => null,
            'guest_ref_asset_uuid' => null,
            'studio_ref_asset_uuid' => null,
            'host_voice_id' => $dimasId ? (int) $dimasId : 0,
            'guest_voice_id' => $nadiaId ? (int) $nadiaId : 0,
            'host_avatar' => 'pria_kasual',
            'guest_avatar' => 'wanita_hijab',
            'host_color' => '#FACC15',
            'guest_color' => '#38BDF8',
            'show_subtitle' => true,
            'subtitle_box' => false,
            'show_speaker_badge' => true,
            'tone' => '',
            'turns' => [],
        ];

        $merged = array_merge($defaults, $overrides ?? []);
        if (! is_array($merged['turns'])) {
            $merged['turns'] = [];
        }

        return $merged;
    }

    /**
     * Build locked English character & studio prompt prefix so every keyframe & Flow/Veo video clip stays consistent.
     *
     * @param  array<string, mixed>  $state
     */
    public static function buildLockPrefix(array $state, string $speaker, string $cameraAngle): string
    {
        $hostDna = trim((string) ($state['host_dna'] ?? ''));
        $guestDna = trim((string) ($state['guest_dna'] ?? ''));
        $studioDna = trim((string) ($state['studio_dna'] ?? ''));

        $parts = [];
        if ($studioDna !== '') {
            $parts[] = "STUDIO LOCK: {$studioDna}";
        }
        if ($cameraAngle === 'mcu_host' || $cameraAngle === 'ots_host' || $cameraAngle === 'wide_two_shot' || $speaker === 'host') {
            if ($hostDna !== '') {
                $parts[] = "HOST LOCK (left side): {$hostDna}";
            }
        }
        if ($cameraAngle === 'mcu_guest' || $cameraAngle === 'ots_guest' || $cameraAngle === 'wide_two_shot' || $speaker === 'guest') {
            if ($guestDna !== '') {
                $parts[] = "GUEST LOCK (right side): {$guestDna}";
            }
        }

        return $parts !== [] ? '['.implode(' | ', $parts).']' : '';
    }

    /**
     * Estimate millisecond windows for dialogue turns based on ~130 WPM before audio is synthesized.
     *
     * @param  list<array<string, mixed>>  $turns
     * @return list<array<string, mixed>>
     */
    public static function estimateTurnTimings(array $turns): array
    {
        $cursor = 0;
        $out = [];
        $wpm = (int) config('studio.voice.words_per_minute', 130);

        foreach ($turns as $idx => $turn) {
            $speaker = ($turn['speaker'] ?? 'host') === 'guest' ? 'guest' : 'host';
            $text = trim((string) ($turn['text'] ?? ''));
            if ($text === '') {
                continue;
            }
            $emotion = trim((string) ($turn['emotion'] ?? 'santai')) ?: 'santai';
            $cameraAngle = trim((string) ($turn['camera_angle'] ?? '')) ?: match (true) {
                $idx === 0 => 'wide_two_shot',
                $speaker === 'host' => ($idx % 3 === 0 ? 'ots_host' : 'mcu_host'),
                default => ($idx % 3 === 0 ? 'ots_guest' : 'mcu_guest'),
            };
            $words = max(1, count(preg_split('/\s+/u', $text) ?: []));
            $durMs = max(1600, (int) round(($words / max(60, $wpm)) * 60000));

            $out[] = [
                'speaker' => $speaker,
                'emotion' => $emotion,
                'camera_angle' => $cameraAngle,
                'text' => $text,
                'image_prompt' => trim((string) ($turn['image_prompt'] ?? '')),
                'flow_prompt' => trim((string) ($turn['flow_prompt'] ?? '')),
                'image_asset_uuid' => $turn['image_asset_uuid'] ?? null,
                'video_asset_uuid' => $turn['video_asset_uuid'] ?? null,
                'start_ms' => $cursor,
                'end_ms' => $cursor + $durMs,
            ];
            $cursor += $durMs + 180;
        }

        return $out;
    }

    /**
     * @param  array{idea: string, duration_minutes: float, podcast_style: string, host_name: string, guest_name: string, tone?: string|null}  $params
     */
    public function enqueueScript(User $user, Project $project, array $params): GenerationJob
    {
        $this->assertHasGeminiKey($user);

        $job = GenerationJob::query()->create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'user_id' => $user->id,
            'type' => GenerationJobType::PodcastScript,
            'provider' => 'gemini',
            'model_slug' => 'gemini-flash-text',
            'payload' => [
                'idea' => $params['idea'],
                'duration_minutes' => $params['duration_minutes'],
                'podcast_style' => $params['podcast_style'],
                'host_name' => $params['host_name'],
                'guest_name' => $params['guest_name'],
                'tone' => $params['tone'] ?? '',
                'language_code' => $project->language_code,
            ],
            'status' => GenerationJobStatus::Queued,
            'idempotency_key' => sha1("podcast_script|{$user->id}|{$project->id}|".md5($params['idea'])."|{$params['duration_minutes']}|".now()->format('YmdHis')),
        ]);

        GeneratePodcastScriptJob::dispatch($job->id);

        return $job;
    }

    /**
     * @param  list<array{speaker: string, emotion: string, text: string}>  $turns
     */
    public function enqueueAudio(
        User $user,
        Project $project,
        array $turns,
        Voice $hostVoice,
        Voice $guestVoice,
    ): GenerationJob {
        $this->assertHasGeminiKey($user);

        $job = GenerationJob::query()->create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'user_id' => $user->id,
            'type' => GenerationJobType::Tts,
            'target_type' => 'podcast_project',
            'target_id' => $project->id,
            'provider' => 'gemini',
            'model_slug' => 'gemini-flash-tts',
            'payload' => [
                'turns' => $turns,
                'host_voice_id' => $hostVoice->id,
                'guest_voice_id' => $guestVoice->id,
                'language_code' => $project->language_code,
            ],
            'status' => GenerationJobStatus::Queued,
            'idempotency_key' => sha1("podcast_audio|{$user->id}|{$project->id}|".md5(json_encode($turns) ?: '')."|{$hostVoice->id}|{$guestVoice->id}|".now()->format('YmdHis')),
        ]);

        GeneratePodcastAudioJob::dispatch($job->id);

        return $job;
    }

    private function assertHasGeminiKey(User $user): void
    {
        if ($this->keyPool->acquire($user, ApiKeyProvider::Gemini) === null) {
            throw new ProviderKeyException(
                'Silakan pasang minimal 1 API key Google Gemini terlebih dahulu.',
                'NO_VALID_KEY',
                retryable: false,
                statusCode: 422,
            );
        }
    }
}
