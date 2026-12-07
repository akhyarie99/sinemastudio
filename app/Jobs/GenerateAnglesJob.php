<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\ApiKeyProvider;
use App\Enums\GenerationJobStatus;
use App\Models\GenerationJob;
use App\Models\Language;
use App\Models\Project;
use App\Models\UserApiKey;
use App\Providers\Ai\Contracts\TextProvider;
use App\Services\Keys\KeyPool;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

final class GenerateAnglesJob implements ShouldQueue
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
            $project = Project::query()->with('niche')->findOrFail($job->project_id);
            $user = $job->user()->firstOrFail();

            $nicheName = $project->niche !== null ? $project->niche->name : 'Umum';
            $nichePrompt = $project->niche !== null ? $project->niche->system_prompt : '';
            $topic = (string) ($job->payload['topic'] ?? $project->topic ?? '');
            $langCode = (string) ($job->payload['language_code'] ?? $project->language_code);
            $lang = Language::query()->where('code', $langCode)->first();
            $langName = $lang !== null ? $lang->name : 'Bahasa Indonesia';

            $system = "Kamu produser konten YouTube senior untuk niche \"{$nicheName}\". {$nichePrompt} "
                .'Tugas: dari topik pengguna, rancang TEPAT 3 angle video yang berbeda secara pendekatan. '
                ."Bahasa: {$langName}. Jangan mengarang fakta spesifik (angka/tahun) kecuali pasti benar.";

            $userPrompt = "Topik: {$topic}";

            $schema = [
                'type' => 'object',
                'required' => ['angles'],
                'properties' => [
                    'angles' => [
                        'type' => 'array',
                        'minItems' => 3,
                        'maxItems' => 3,
                        'items' => [
                            'type' => 'object',
                            'required' => ['title', 'perspective', 'hook'],
                            'properties' => [
                                'title' => ['type' => 'string'],
                                'perspective' => ['type' => 'string'],
                                'hook' => ['type' => 'string'],
                            ],
                        ],
                    ],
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

            $angles = array_slice(is_array($result['angles'] ?? null) ? $result['angles'] : [], 0, 3);
            $project->forceFill(['angles' => $angles])->save();

            $job->forceFill([
                'status' => GenerationJobStatus::Succeeded,
                'result' => ['angles' => $angles],
                'finished_at' => now(),
            ])->save();
        } catch (Throwable $e) {
            $job->forceFill([
                'status' => GenerationJobStatus::Failed,
                'error_code' => 'ANGLES_FAILED',
                'error_message' => $e->getMessage(),
                'finished_at' => now(),
            ])->save();
        }
    }
}
