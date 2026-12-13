<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\ApiKeyProvider;
use App\Enums\GenerationJobStatus;
use App\Enums\ProjectStatus;
use App\Models\GenerationJob;
use App\Models\Project;
use App\Models\Scene;
use App\Models\Shot;
use App\Models\UserApiKey;
use App\Providers\Ai\Contracts\TextProvider;
use App\Services\Keys\KeyPool;
use App\Services\Studio\ArabicTashkeelService;
use App\Services\Studio\CharacterDnaService;
use App\Services\Studio\StudioScriptService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

final class GenerateScriptJob implements ShouldQueue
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

    public function handle(
        KeyPool $keyPool,
        TextProvider $textProvider,
        StudioScriptService $scriptService,
    ): void {
        $job = GenerationJob::query()->findOrFail($this->generationJobId);
        $job->forceFill([
            'status' => GenerationJobStatus::Running,
            'attempts' => $job->attempts + 1,
            'started_at' => now(),
        ])->save();

        try {
            $project = Project::query()->with(['niche', 'visualStyle'])->findOrFail($job->project_id);
            $user = $job->user()->firstOrFail();

            $minutes = (float) ($job->payload['duration_minutes'] ?? $project->duration_minutes);
            $totalScenes = (int) ($job->payload['scene_count'] ?? $scriptService->calculateSceneCount($minutes));
            $batchSize = (int) config('studio.script.batch_size', 6);
            $wordsPerScene = (int) round((max(1.0, $minutes) * (int) config('studio.script.words_per_minute', 130)) / max(1, $totalScenes));

            $angle = $project->chosen_angle ?? [
                'title' => $project->title,
                'perspective' => '',
                'hook' => '',
            ];

            $nicheName = $project->niche !== null ? $project->niche->name : 'Umum';
            $nichePrompt = $project->niche !== null ? $project->niche->system_prompt : '';
            $styleName = $project->visualStyle !== null ? $project->visualStyle->name : 'Sinematik Realistis';
            $styleSuffix = $project->visualStyle !== null ? $project->visualStyle->thumbnail_suffix : '';

            $seriesNote = '';
            $seriesContext = is_array($angle['series_context'] ?? null) ? $angle['series_context'] : null;
            if ($seriesContext !== null) {
                $partNum = (int) ($seriesContext['part'] ?? 1);
                $totalParts = (int) ($seriesContext['total_parts'] ?? 1);
                $prevSummary = trim((string) ($seriesContext['previous_summary'] ?? ''));
                $epSummary = trim((string) ($seriesContext['episode_summary'] ?? ''));
                $cliff = trim((string) ($seriesContext['cliffhanger'] ?? ''));
                $seriesNote = " KONTEKS CERITA BERSERI: Ini adalah Part {$partNum} dari {$totalParts} episode berkesinambungan. "
                    .($prevSummary !== '' ? "Ringkasan episode sebelumnya: {$prevSummary}. " : 'Ini episode pembuka seri. ')
                    .($epSummary !== '' ? "Fokus plot Part {$partNum}: {$epSummary}. " : '')
                    .($partNum < $totalParts && $cliff !== ''
                        ? "Akhiri adegan terakhir dengan jembatan/cliffhanger ke Part berikutnya: {$cliff}. "
                        : 'Ini episode penutup/klimaks seri, berikan resolusi kuat. ')
                    .'Jangan mengulang detail yang sudah dibahas di episode sebelumnya; lanjutkan cerita secara berurutan.';
            }

            /** @var list<array<string, mixed>> $allScenes */
            $allScenes = [];
            $previousSummary = 'Belum ada (ini adegan pembuka).';

            for ($from = 1; $from <= $totalScenes; $from += $batchSize) {
                $to = min($totalScenes, $from + $batchSize - 1);
                $expectedCount = ($to - $from) + 1;

                $arabicRule = ArabicTashkeelService::promptInstruction($project->language_code, $nicheName.' '.$angle['title']);

                $system = "Penulis naskah dokumenter YouTube. Niche: {$nicheName}. {$nichePrompt} Gaya visual: {$styleName}. "
                    ."Judul terpilih: {$angle['title']}. Sudut pandang: {$angle['perspective']}. Hook: {$angle['hook']}.{$seriesNote} "
                    .$arabicRule
                    ."Durasi total: {$minutes} menit → {$totalScenes} adegan, ±{$wordsPerScene} kata narasi/adegan. "
                    .'Aturan: adegan 1 memakai hook; tiap adegan membahas subtopik BERBEDA (tanpa pengulangan atau judul duplikat); '
                    .'transisi mengalir; adegan terakhir berisi penutup + ajakan like/subscribe singkat. '
                    .'Tiap adegan WAJIB punya 4 shot berurutan (establishing → detail → aksi → penutup visual), '
                    .'tiap shot: judul pendek + prompt visual 1–2 kalimat deskriptif TANPA teks/nama merek.';

                $userPrompt = "Batch: tulis tepat {$expectedCount} adegan ({$from}–{$to}) untuk bahasa {$project->language_code}.\n"
                    ."Ringkasan adegan sebelumnya: {$previousSummary}";

                $schema = [
                    'type' => 'object',
                    'required' => ['scenes'],
                    'properties' => [
                        'scenes' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'required' => ['index', 'title', 'narration', 'shots'],
                                'properties' => [
                                    'index' => ['type' => 'integer'],
                                    'title' => ['type' => 'string'],
                                    'narration' => ['type' => 'string'],
                                    'shots' => [
                                        'type' => 'array',
                                        'items' => [
                                            'type' => 'object',
                                            'required' => ['title', 'visual_prompt'],
                                            'properties' => [
                                                'title' => ['type' => 'string'],
                                                'visual_prompt' => ['type' => 'string'],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ];

                $batchResult = $keyPool->runWithRotation(
                    $user,
                    ApiKeyProvider::Gemini,
                    function (UserApiKey $key) use ($textProvider, $system, $userPrompt, $schema, $job): array {
                        $job->forceFill(['api_key_id' => $key->id])->save();

                        return $textProvider->generateJson($system, $userPrompt, $schema, $key);
                    },
                );

                $batchScenes = is_array($batchResult['scenes'] ?? null) ? $batchResult['scenes'] : [];
                $titlesInBatch = [];
                foreach ($batchScenes as $sc) {
                    if (is_array($sc)) {
                        $allScenes[] = $sc;
                        $titlesInBatch[] = (string) ($sc['title'] ?? '');
                    }
                }
                $previousSummary = implode('; ', array_filter($titlesInBatch)) ?: $previousSummary;
            }

            $allScenes = $scriptService->ensureUniqueSceneTitles($allScenes);

            // Generate YouTube SEO Package
            $seoSchema = [
                'type' => 'object',
                'required' => ['titles', 'description', 'hashtags', 'thumbnail_prompt'],
                'properties' => [
                    'titles' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'description' => ['type' => 'string'],
                    'hashtags' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'thumbnail_prompt' => ['type' => 'string'],
                ],
            ];

            $seoResult = $keyPool->runWithRotation(
                $user,
                ApiKeyProvider::Gemini,
                fn (UserApiKey $key): array => $textProvider->generateJson(
                    'Kamu pakar SEO YouTube. Buat 3 judul alternatif ≤ 70 karakter, deskripsi ~100 kata dengan CTA like/subscribe, 6-10 hashtag, dan 1 prompt thumbnail Bahasa Inggris.',
                    "Judul utama: {$angle['title']}. Topik: {$project->topic}. Rasio: {$project->aspect_ratio}. Gaya thumbnail: {$styleSuffix}",
                    $seoSchema,
                    $key,
                ),
            );

            $lockBlock = is_array($project->character_dna) && $project->character_dna !== []
                ? app(CharacterDnaService::class)->buildLockBlock($project->character_dna)
                : '';

            DB::transaction(function () use ($project, $allScenes, $seoResult, $lockBlock): void {
                $project->scenes()->delete();

                foreach ($allScenes as $sIdx => $sceneData) {
                    $scene = Scene::query()->create([
                        'project_id' => $project->id,
                        'position' => $sIdx + 1,
                        'title' => (string) ($sceneData['title'] ?? 'Adegan '.($sIdx + 1)),
                        'narration' => ArabicTashkeelService::formatMultilingualLines((string) ($sceneData['narration'] ?? '')),
                        'voice_status' => 'empty',
                    ]);

                    $shots = is_array($sceneData['shots'] ?? null) ? array_values($sceneData['shots']) : [];
                    for ($shIdx = 0; $shIdx < 4; $shIdx++) {
                        $shotData = is_array($shots[$shIdx] ?? null) ? $shots[$shIdx] : [];
                        $basePrompt = (string) ($shotData['visual_prompt'] ?? $scene->title.' visual shot '.($shIdx + 1));
                        $prompt = $lockBlock !== '' ? trim("{$lockBlock} {$basePrompt}") : $basePrompt;

                        $cameraPool = ['zoom_in', 'pan_right', 'zoom_out', 'pan_left', 'tilt_up', 'tilt_down'];
                        Shot::query()->create([
                            'scene_id' => $scene->id,
                            'position' => $shIdx + 1,
                            'title' => (string) ($shotData['title'] ?? 'Shot '.($shIdx + 1)),
                            'image_prompt' => $prompt,
                            'video_prompt' => $prompt,
                            'image_status' => 'empty',
                            'video_status' => 'empty',
                            'camera_effect' => $cameraPool[($scene->position * 4 + $shIdx) % count($cameraPool)],
                            'overlay_effect' => 'none',
                        ]);
                    }
                }

                $project->forceFill([
                    'seo' => $seoResult,
                    'status' => ProjectStatus::Scripted,
                ])->save();
            });

            $job->forceFill([
                'status' => GenerationJobStatus::Succeeded,
                'result' => [
                    'scene_count' => count($allScenes),
                    'seo' => $seoResult,
                ],
                'finished_at' => now(),
            ])->save();
        } catch (Throwable $e) {
            $job->forceFill([
                'status' => GenerationJobStatus::Failed,
                'error_code' => 'SCRIPT_FAILED',
                'error_message' => $e->getMessage(),
                'finished_at' => now(),
            ])->save();
        }
    }
}
