<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\ApiKeyProvider;
use App\Enums\GenerationJobStatus;
use App\Models\GenerationJob;
use App\Models\Project;
use App\Models\UserApiKey;
use App\Providers\Ai\Contracts\TextProvider;
use App\Services\Keys\KeyPool;
use App\Services\Studio\ArabicTashkeelService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

final class GenerateMotionScriptJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 2;

    public function __construct(
        public readonly int $generationJobId,
    ) {
        $this->onQueue('ai-text');
    }

    public function handle(KeyPool $keyPool, TextProvider $textProvider): void
    {
        $job = GenerationJob::query()->findOrFail($this->generationJobId);
        $job->forceFill([
            'status' => GenerationJobStatus::Running,
            'attempts' => $job->attempts + 1,
            'started_at' => now(),
        ])->save();

        try {
            $project = Project::query()->with('motionStyle')->findOrFail($job->project_id);
            $user = $job->user()->firstOrFail();

            $idea = (string) ($job->payload['idea'] ?? $project->topic ?? '');
            $minutes = (float) ($job->payload['duration_minutes'] ?? $project->duration_minutes);
            $targetWords = min(
                (int) config('studio.motion.max_words', 380),
                max(50, (int) round($minutes * (int) config('studio.motion.words_per_minute', 127))),
            );

            $styleName = $project->motionStyle !== null ? $project->motionStyle->name : 'Stickman';
            $directorPrompt = $project->motionStyle !== null ? $project->motionStyle->director_prompt : '';
            $arabicRule = ArabicTashkeelService::promptInstruction($project->language_code, $idea);

            $system = "Kamu penulis naskah video pendek animasi 2D gaya \"{$styleName}\". {$directorPrompt} "
                .$arabicRule
                ."Tulis narasi mengalir tanpa label adegan, cocok dibacakan voice over sekitar {$targetWords} kata (maksimal 380 kata).";

            $userPrompt = "Ide video: {$idea}\nBahasa: {$project->language_code}\nTarget kata: {$targetWords}.";

            $schema = [
                'type' => 'object',
                'required' => ['title', 'narration'],
                'properties' => [
                    'title' => ['type' => 'string'],
                    'narration' => ['type' => 'string'],
                ],
            ];

            $result = $keyPool->runWithRotation(
                $user,
                ApiKeyProvider::Gemini,
                function (UserApiKey $key) use ($textProvider, $system, $userPrompt, $schema, $job): array {
                    $job->forceFill(['api_key_id' => $key->id])->save();

                    return $textProvider->generateJson($system, $userPrompt, $schema, $key);
                },
            );

            $narration = trim((string) ($result['narration'] ?? ''));
            if (ArabicTashkeelService::needsTashkeel($narration)) {
                $narration = app(ArabicTashkeelService::class)->vocalize($user, $narration);
            }
            $narration = ArabicTashkeelService::formatMultilingualLines($narration);
            $result['narration'] = $narration;

            $project->forceFill([
                'title' => (string) ($result['title'] ?? $project->title),
                'topic' => $idea,
                'render_settings' => array_merge($project->render_settings ?? [], [
                    'motion_script' => $narration,
                ]),
            ])->save();

            $job->forceFill([
                'status' => GenerationJobStatus::Succeeded,
                'result' => $result,
                'finished_at' => now(),
            ])->save();
        } catch (Throwable $e) {
            $job->forceFill([
                'status' => GenerationJobStatus::Failed,
                'error_code' => 'MOTION_SCRIPT_FAILED',
                'error_message' => $e->getMessage(),
                'finished_at' => now(),
            ])->save();
        }
    }
}
