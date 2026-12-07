<?php

declare(strict_types=1);

namespace App\Services\Motion;

use App\Enums\ApiKeyProvider;
use App\Enums\GenerationJobStatus;
use App\Enums\GenerationJobType;
use App\Exceptions\ProviderKeyException;
use App\Jobs\GenerateMotionScriptJob;
use App\Jobs\GenerateMotionVoiceJob;
use App\Jobs\MotionPlanJob;
use App\Models\GenerationJob;
use App\Models\MotionPlan;
use App\Models\Project;
use App\Models\User;
use App\Models\Voice;
use App\Services\Keys\KeyPool;
use Illuminate\Support\Str;

final class MotionService
{
    public function __construct(
        private readonly KeyPool $keyPool,
        private readonly MotionPlanSanitizer $sanitizer,
    ) {
    }

    public function enqueueScript(User $user, Project $project, string $idea, float $durationMinutes): GenerationJob
    {
        $this->assertHasGeminiKey($user);

        $job = GenerationJob::query()->create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'user_id' => $user->id,
            'type' => GenerationJobType::MotionScript,
            'provider' => 'gemini',
            'model_slug' => 'gemini-flash-text',
            'payload' => [
                'idea' => $idea,
                'duration_minutes' => $durationMinutes,
                'language_code' => $project->language_code,
            ],
            'status' => GenerationJobStatus::Queued,
            'idempotency_key' => sha1("motion_script|{$user->id}|{$project->id}|{$idea}|{$durationMinutes}|".now()->format('YmdHi')),
        ]);

        GenerateMotionScriptJob::dispatch($job->id);

        return $job;
    }

    public function enqueueVoice(User $user, Project $project, string $scriptText, Voice $voice, ?string $styleNote): GenerationJob
    {
        $this->assertHasGeminiKey($user);

        $job = GenerationJob::query()->create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'user_id' => $user->id,
            'type' => GenerationJobType::Tts,
            'target_type' => 'motion_plan',
            'target_id' => $project->id,
            'provider' => 'gemini',
            'model_slug' => 'gemini-flash-tts',
            'payload' => [
                'script_text' => $scriptText,
                'voice_id' => $voice->id,
                'style_note' => $styleNote,
                'language_code' => $project->language_code,
            ],
            'status' => GenerationJobStatus::Queued,
            'idempotency_key' => sha1("motion_voice|{$user->id}|{$project->id}|".md5($scriptText)."|{$voice->id}|".now()->format('YmdHis')),
        ]);

        GenerateMotionVoiceJob::dispatch($job->id);

        return $job;
    }

    public function enqueuePlan(
        User $user,
        Project $project,
        string $scriptText,
        string $orientation,
        bool $showSubtitle,
        ?string $directorNote,
    ): GenerationJob {
        $this->assertHasGeminiKey($user);

        $job = GenerationJob::query()->create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'user_id' => $user->id,
            'type' => GenerationJobType::MotionPlan,
            'target_type' => 'motion_plan',
            'target_id' => $project->id,
            'provider' => 'gemini',
            'model_slug' => 'gemini-flash-text',
            'payload' => [
                'script_text' => $scriptText,
                'orientation' => $orientation,
                'show_subtitle' => $showSubtitle,
                'director_note' => $directorNote,
            ],
            'status' => GenerationJobStatus::Queued,
            'idempotency_key' => sha1("motion_plan|{$user->id}|{$project->id}|".md5($scriptText)."|{$orientation}|".now()->format('YmdHis')),
        ]);

        MotionPlanJob::dispatch($job->id);

        return $job;
    }

    /**
     * @param  array<string, mixed>  $rawPlan
     */
    public function saveManualPlan(Project $project, array $rawPlan): MotionPlan
    {
        $renderer = $project->motionStyle !== null ? $project->motionStyle->renderer : 'stickman';
        $existing = $project->motionPlan;

        $sanitized = $this->sanitizer->sanitize(
            raw: $rawPlan,
            styleRenderer: $renderer,
            orientation: in_array($project->aspect_ratio, ['9:16', '16:9'], true) ? $project->aspect_ratio : '9:16',
            audioDurationMs: $existing !== null ? $existing->audio_duration_ms : null,
        );

        return MotionPlan::query()->updateOrCreate(
            ['project_id' => $project->id],
            [
                'plan' => $sanitized['plan'],
                'auto_fix_log' => $sanitized['fixes'],
                'version' => ($existing !== null ? $existing->version : 0) + 1,
            ],
        );
    }

    /**
     * @param  list<array<string, mixed>>  $scenes
     * @return list<array<string, mixed>>
     */
    public function alignPlanScenesToAudio(array $scenes, int $audioDurationMs): array
    {
        return $this->sanitizer->alignScenesToAudio($scenes, $audioDurationMs);
    }

    private function assertHasGeminiKey(User $user): void
    {
        $hasValid = $this->keyPool->acquire($user, ApiKeyProvider::Gemini) !== null;
        if (! $hasValid) {
            throw new ProviderKeyException(
                'Silakan pasang minimal 1 API key Google Gemini terlebih dahulu.',
                'NO_VALID_KEY',
                retryable: false,
                statusCode: 422,
            );
        }
    }
}
