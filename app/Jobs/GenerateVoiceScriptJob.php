<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\ApiKeyProvider;
use App\Enums\GenerationJobStatus;
use App\Enums\ProjectStatus;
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

final class GenerateVoiceScriptJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 2;

    public int $timeout = 120;

    public function __construct(
        public readonly int $generationJobId,
    ) {
        $this->onQueue('ai-text');
    }

    public function handle(KeyPool $keyPool, TextProvider $textProvider, ArabicTashkeelService $tashkeel): void
    {
        $job = GenerationJob::query()->findOrFail($this->generationJobId);
        $job->forceFill([
            'status' => GenerationJobStatus::Running,
            'attempts' => $job->attempts + 1,
            'started_at' => now(),
        ])->save();

        try {
            $project = Project::query()->findOrFail($job->project_id);
            $user = $job->user()->firstOrFail();

            $idea = (string) ($job->payload['idea'] ?? $project->topic ?? '');
            $minutes = max(0.5, min(15.0, (float) ($job->payload['duration_minutes'] ?? $project->duration_minutes)));
            $wpm = (int) config('studio.voice.words_per_minute', 130);
            $targetWords = max(65, (int) round($minutes * $wpm));
            $tone = trim((string) ($job->payload['tone'] ?? ''));

            $toneInstruction = $tone !== '' ? "Gaya/nuansa cerita: {$tone}. " : '';
            $arabicRule = ArabicTashkeelService::promptInstruction($project->language_code, $idea.' '.$tone);

            $system = 'Kamu penulis naskah narasi voice over profesional. '
                .$toneInstruction
                .$arabicRule
                .'Tulis narasi cerita yang mengalir alami, ekspresif saat dibacakan, dan TANPA label adegan, tanpa heading, tanpa nomor babak, dan tanpa catatan visual. '
                ."Panjang naskah harus mendekati {$targetWords} kata agar durasi bacanya sekitar {$minutes} menit.";

            $userPrompt = "Ide / Topik Cerita: {$idea}\nBahasa: {$project->language_code}\nTarget kata: {$targetWords} kata ({$minutes} menit).";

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
                $narration = $tashkeel->vocalize($user, $narration);
            }
            $narration = ArabicTashkeelService::formatMultilingualLines($narration);
            $title = trim((string) ($result['title'] ?? '')) ?: $project->title;

            $project->forceFill([
                'title' => $title,
                'topic' => $idea,
                'duration_minutes' => $minutes,
                'status' => ProjectStatus::Scripted,
                'render_settings' => array_merge($project->render_settings ?? [], [
                    'voice_script' => $narration,
                    'voice_tone' => $tone,
                ]),
            ])->save();

            $job->forceFill([
                'status' => GenerationJobStatus::Succeeded,
                'result' => [
                    'title' => $title,
                    'narration' => $narration,
                ],
                'finished_at' => now(),
            ])->save();
        } catch (Throwable $e) {
            $job->forceFill([
                'status' => GenerationJobStatus::Failed,
                'error_code' => 'VOICE_SCRIPT_FAILED',
                'error_message' => $e->getMessage(),
                'finished_at' => now(),
            ])->save();
        }
    }
}
