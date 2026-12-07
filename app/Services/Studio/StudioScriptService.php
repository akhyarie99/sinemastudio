<?php

declare(strict_types=1);

namespace App\Services\Studio;

use App\Enums\ApiKeyProvider;
use App\Enums\GenerationJobStatus;
use App\Enums\GenerationJobType;
use App\Exceptions\ProviderKeyException;
use App\Jobs\GenerateAnglesJob;
use App\Jobs\GenerateScriptJob;
use App\Models\GenerationJob;
use App\Models\Project;
use App\Models\User;
use App\Services\Keys\KeyPool;
use Illuminate\Support\Str;

final class StudioScriptService
{
    public function __construct(
        private readonly KeyPool $keyPool,
        private readonly ModerationService $moderation,
    ) {
    }

    public function calculateSceneCount(float $durationMinutes): int
    {
        $min = (int) config('studio.script.min_scenes', 3);
        $max = (int) config('studio.script.max_scenes', 42);
        $perMin = (float) config('studio.script.scenes_per_minute', 1.6);

        return max($min, min($max, (int) round($durationMinutes * $perMin)));
    }

    public function enqueueAngles(User $user, Project $project, string $topic, string $languageCode): GenerationJob
    {
        $this->moderation->assertSafe($topic, $user, 'angles');
        $this->assertHasGeminiKey($user);

        $project->forceFill([
            'topic' => $topic,
            'language_code' => $languageCode,
        ])->save();

        $job = GenerationJob::query()->create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'user_id' => $user->id,
            'type' => GenerationJobType::Angles,
            'provider' => 'gemini',
            'model_slug' => 'gemini-flash-text',
            'payload' => [
                'topic' => $topic,
                'language_code' => $languageCode,
            ],
            'status' => GenerationJobStatus::Queued,
            'idempotency_key' => sha1("angles|{$user->id}|{$project->id}|{$topic}|{$languageCode}|".now()->format('YmdHis')),
        ]);

        GenerateAnglesJob::dispatch($job->id);

        return $job;
    }

    public function enqueueScript(User $user, Project $project, int $angleIndex, float $durationMinutes): GenerationJob
    {
        $this->assertHasGeminiKey($user);

        $angles = $project->angles ?? [];
        $chosen = $angles[$angleIndex] ?? null;
        if (is_array($chosen)) {
            $project->forceFill([
                'chosen_angle' => $chosen,
                'title' => (string) ($chosen['title'] ?? $project->title),
                'duration_minutes' => $durationMinutes,
            ])->save();
        } else {
            $project->forceFill(['duration_minutes' => $durationMinutes])->save();
        }

        $job = GenerationJob::query()->create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'user_id' => $user->id,
            'type' => GenerationJobType::Script,
            'provider' => 'gemini',
            'model_slug' => 'gemini-flash-text',
            'payload' => [
                'angle_index' => $angleIndex,
                'duration_minutes' => $durationMinutes,
                'scene_count' => $this->calculateSceneCount($durationMinutes),
            ],
            'status' => GenerationJobStatus::Queued,
            'idempotency_key' => sha1("script|{$user->id}|{$project->id}|{$angleIndex}|{$durationMinutes}|".now()->format('YmdHis')),
        ]);

        GenerateScriptJob::dispatch($job->id);

        return $job;
    }

    /**
     * Ensure generated scenes have unique titles and non-repetitive subtopics.
     *
     * @param  list<array<string, mixed>>  $scenes
     * @return list<array<string, mixed>>
     */
    public function ensureUniqueSceneTitles(array $scenes): array
    {
        $seenTitles = [];

        foreach ($scenes as $index => $scene) {
            $title = trim((string) ($scene['title'] ?? ''));
            if ($title === '') {
                $title = 'Adegan '.($index + 1);
            }

            $normalized = mb_strtolower($title);
            if (isset($seenTitles[$normalized])) {
                $seenTitles[$normalized]++;
                $title = "{$title} (Bagian {$seenTitles[$normalized]})";
            } else {
                $seenTitles[$normalized] = 1;
            }

            $scenes[$index]['title'] = $title;
        }

        return $scenes;
    }

    private function assertHasGeminiKey(User $user): void
    {
        $key = $this->keyPool->acquire($user, ApiKeyProvider::Gemini);
        if ($key === null) {
            throw new ProviderKeyException(
                'Silakan pasang minimal 1 API key Google Gemini terlebih dahulu.',
                'NO_VALID_KEY',
                retryable: false,
                statusCode: 422,
            );
        }
    }
}
