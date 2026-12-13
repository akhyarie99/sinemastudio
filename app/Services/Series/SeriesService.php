<?php

declare(strict_types=1);

namespace App\Services\Series;

use App\Enums\ApiKeyProvider;
use App\Enums\GenerationJobStatus;
use App\Enums\GenerationJobType;
use App\Enums\ProjectType;
use App\Exceptions\ProviderKeyException;
use App\Jobs\GenerateScriptJob;
use App\Models\GenerationJob;
use App\Models\Language;
use App\Models\Project;
use App\Models\User;
use App\Models\UserApiKey;
use App\Models\VideoSeries;
use App\Providers\Ai\Contracts\TextProvider;
use App\Services\Keys\KeyPool;
use App\Services\Studio\CharacterDnaService;
use App\Services\Studio\StudioScriptService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SeriesService
{
    private const OUTLINE_BATCH_SIZE = 10;

    public function __construct(
        private readonly KeyPool $keyPool,
        private readonly TextProvider $textProvider,
        private readonly StudioScriptService $scriptService,
        private readonly CharacterDnaService $characterDnaService,
    ) {
    }

    /**
     * Generate or extend the chronological series outline in batches so arbitrary episode counts succeed reliably.
     *
     * @return list<array<string, mixed>>
     */
    public function generateOutline(User $user, VideoSeries $series, ?int $startPart = null, ?int $endPart = null): array
    {
        $this->assertHasGeminiKey($user);

        $series->loadMissing('niche');
        $totalCount = max(2, (int) $series->episode_count);
        $from = max(1, $startPart ?? 1);
        $to = min($totalCount, max($from, $endPart ?? $totalCount));

        $existingByPart = [];
        foreach (is_array($series->outline) ? $series->outline : [] as $item) {
            if (! is_array($item)) {
                continue;
            }
            $partNo = (int) ($item['part'] ?? 0);
            if ($partNo >= 1) {
                $existingByPart[$partNo] = $item;
            }
        }

        $lang = Language::query()->where('code', $series->language_code)->first();
        $langName = $lang !== null ? $lang->name : 'Bahasa Indonesia';
        $nicheName = $series->niche !== null ? $series->niche->name : 'Umum';
        $nichePrompt = $series->niche !== null ? $series->niche->system_prompt : '';

        $anglesBlock = $this->formatAnglesContext($series->source_angles);
        $suggestedDna = is_array($series->character_dna) ? $series->character_dna : null;

        for ($batchStart = $from; $batchStart <= $to; $batchStart += self::OUTLINE_BATCH_SIZE) {
            $batchEnd = min($to, $batchStart + self::OUTLINE_BATCH_SIZE - 1);
            $batchCount = ($batchEnd - $batchStart) + 1;

            $prevDigest = $this->buildPreviousDigest($existingByPart, $batchStart);

            $system = "Kamu adalah showrunner & penulis skenario seri video bersambung senior untuk niche \"{$nicheName}\". {$nichePrompt} "
                ."Bahasa utama narasi: {$langName}. "
                ."Tugasmu menyusun outline seri video berkelanjutan dari Part {$batchStart} hingga Part {$batchEnd} (total seri {$totalCount} part) yang saling menyambung erat tanpa mengulang topik yang sudah dibahas di part sebelumnya. "
                .'Setiap part harus memiliki hook pembuka yang kuat, alur perkembangan cerita yang jelas, dan cliffhanger/jembatan mulus ke part berikutnya (kecuali part terakhir seri yang memberi penutup memuaskan). '
                .'Jika belum ada kunci karakter utama, sertakan juga deskripsi singkat tokoh utama agar konsisten di semua part.';

            $userPrompt = implode("\n", array_filter([
                "Judul Seri: {$series->title}",
                "Topik Inti: {$series->topic}",
                "Total Target Episode: {$totalCount} Part (batch ini membuat Part {$batchStart} s/d Part {$batchEnd})",
                $anglesBlock !== '' ? "Sumber Angle Pilihan:\n{$anglesBlock}" : null,
                $prevDigest !== '' ? "Ringkasan Part Sebelumnya (WAJIB DILANJUTKAN, JANGAN DIULANG):\n{$prevDigest}" : null,
            ]));

            $schema = [
                'type' => 'object',
                'required' => ['episodes'],
                'properties' => [
                    'character_name' => ['type' => 'string'],
                    'character_visual_summary' => ['type' => 'string'],
                    'episodes' => [
                        'type' => 'array',
                        'minItems' => $batchCount,
                        'maxItems' => $batchCount,
                        'items' => [
                            'type' => 'object',
                            'required' => ['part', 'title', 'summary', 'hook', 'cliffhanger'],
                            'properties' => [
                                'part' => ['type' => 'integer'],
                                'title' => ['type' => 'string'],
                                'summary' => ['type' => 'string'],
                                'hook' => ['type' => 'string'],
                                'cliffhanger' => ['type' => 'string'],
                            ],
                        ],
                    ],
                ],
            ];

            $result = $this->keyPool->runWithRotation(
                $user,
                ApiKeyProvider::Gemini,
                fn (UserApiKey $key): array => $this->textProvider->generateJson($system, $userPrompt, $schema, $key),
            );

            if ($suggestedDna === null || $this->characterDnaService->buildLockBlock($suggestedDna) === '') {
                $charName = trim((string) ($result['character_name'] ?? ''));
                $charDetails = trim((string) ($result['character_visual_summary'] ?? ''));
                if ($charName !== '' || $charDetails !== '') {
                    $suggestedDna = [
                        'name' => $charName !== '' ? $charName : 'Tokoh Utama',
                        'age_gender' => '',
                        'face_hair' => $charDetails,
                        'posture' => '',
                        'clothing' => '',
                        'details' => '',
                    ];
                }
            }

            $rawEpisodes = is_array($result['episodes'] ?? null) ? array_values($result['episodes']) : [];
            for ($offset = 0; $offset < $batchCount; $offset++) {
                $targetPart = $batchStart + $offset;
                $ep = is_array($rawEpisodes[$offset] ?? null) ? $rawEpisodes[$offset] : [];
                $existingByPart[$targetPart] = [
                    'part' => $targetPart,
                    'title' => trim((string) ($ep['title'] ?? '')) ?: "Babak {$targetPart}: {$series->title}",
                    'summary' => trim((string) ($ep['summary'] ?? '')) ?: "Lanjutan cerita bagian {$targetPart} dari topik {$series->topic}.",
                    'hook' => trim((string) ($ep['hook'] ?? '')) ?: "Di bagian ke-{$targetPart} ini, konflik semakin memuncak...",
                    'cliffhanger' => trim((string) ($ep['cliffhanger'] ?? '')) ?: ($targetPart >= $totalCount
                        ? 'Kesimpulan akhir dari perjalanan seri ini.'
                        : 'Saksikan kelanjutannya di Part '.($targetPart + 1).'.'),
                ];
            }
        }

        ksort($existingByPart);
        $finalOutline = array_values(array_filter(
            $existingByPart,
            static fn (array $item): bool => (int) ($item['part'] ?? 0) >= 1 && (int) ($item['part'] ?? 0) <= $totalCount,
        ));

        $series->forceFill([
            'outline' => $finalOutline,
            'character_dna' => $suggestedDna ?? $series->character_dna,
            'status' => 'ready',
        ])->save();

        $this->ensureEpisodeProjects($series);

        return $finalOutline;
    }

    /**
     * Create or sync child Video projects for every Part (1..episode_count) in this series.
     *
     * @return Collection<int, Project>
     */
    public function ensureEpisodeProjects(VideoSeries $series): Collection
    {
        $series->refresh();
        $outline = is_array($series->outline) ? array_values($series->outline) : [];
        $outlineByPart = [];
        foreach ($outline as $item) {
            if (is_array($item) && isset($item['part'])) {
                $outlineByPart[(int) $item['part']] = $item;
            }
        }

        $totalParts = max(2, (int) $series->episode_count);

        return DB::transaction(function () use ($series, $outlineByPart, $totalParts): Collection {
            $projects = Project::query()
                ->where('video_series_id', $series->id)
                ->orderBy('series_part_number')
                ->get()
                ->keyBy('series_part_number');

            $result = collect();
            $previousSummary = '';

            for ($part = 1; $part <= $totalParts; $part++) {
                $ep = $outlineByPart[$part] ?? [
                    'part' => $part,
                    'title' => "Babak {$part}",
                    'summary' => "Kelanjutan cerita Part {$part} dari {$series->title}.",
                    'hook' => '',
                    'cliffhanger' => '',
                ];

                $epTitle = trim((string) ($ep['title'] ?? "Babak {$part}"));
                $epSummary = trim((string) ($ep['summary'] ?? ''));
                $epHook = trim((string) ($ep['hook'] ?? ''));
                $epCliffhanger = trim((string) ($ep['cliffhanger'] ?? ''));
                $projectTitle = "Part {$part} — {$epTitle}";

                $chosenAngle = [
                    'title' => $projectTitle,
                    'perspective' => $epSummary,
                    'hook' => $epHook,
                    'series_context' => [
                        'series_title' => $series->title,
                        'part' => $part,
                        'total_parts' => $totalParts,
                        'previous_summary' => $previousSummary,
                        'episode_summary' => $epSummary,
                        'cliffhanger' => $epCliffhanger,
                    ],
                ];

                /** @var Project|null $project */
                $project = $projects->get($part);
                if ($project === null) {
                    $project = Project::query()->create([
                        'uuid' => (string) Str::uuid(),
                        'user_id' => $series->user_id,
                        'video_series_id' => $series->id,
                        'series_part_number' => $part,
                        'type' => ProjectType::Video,
                        'niche_id' => $series->niche_id,
                        'visual_style_id' => $series->visual_style_id,
                        'voice_id' => $series->voice_id,
                        'title' => $projectTitle,
                        'topic' => $series->topic,
                        'language_code' => $series->language_code,
                        'aspect_ratio' => $series->aspect_ratio,
                        'duration_minutes' => $series->duration_per_episode,
                        'angles' => $series->source_angles,
                        'chosen_angle' => $chosenAngle,
                        'character_dna' => $series->character_dna,
                        'character_ref_asset_id' => $series->character_ref_asset_id,
                        'progress_pct' => 0,
                    ]);
                } else {
                    $updates = [
                        'chosen_angle' => $chosenAngle,
                        'character_dna' => $series->character_dna ?? $project->character_dna,
                        'character_ref_asset_id' => $series->character_ref_asset_id ?? $project->character_ref_asset_id,
                        'visual_style_id' => $series->visual_style_id ?? $project->visual_style_id,
                        'voice_id' => $series->voice_id ?? $project->voice_id,
                    ];

                    if ($project->scenes()->count() === 0) {
                        $updates['title'] = $projectTitle;
                        $updates['duration_minutes'] = $series->duration_per_episode;
                        $updates['aspect_ratio'] = $series->aspect_ratio;
                    }

                    $project->forceFill($updates)->save();
                }

                $previousSummary = trim("{$epTitle}: {$epSummary}");
                $result->push($project);
            }

            return $result;
        });
    }

    /**
     * Save Character DNA on series and propagate CHARACTER LOCK to all episode projects and existing shots.
     *
     * @param  array<string, mixed>  $dna
     */
    public function applyCharacterDna(VideoSeries $series, array $dna): int
    {
        $series->forceFill(['character_dna' => $dna])->save();
        $projects = $this->ensureEpisodeProjects($series);

        $updatedShots = 0;
        foreach ($projects as $project) {
            $updatedShots += $this->characterDnaService->applyToProject($project, $dna);
        }

        return $updatedShots;
    }

    /**
     * Enqueue script generation jobs for requested part numbers (or all parts missing scenes).
     *
     * @param  list<int>|null  $partNumbers
     * @return list<GenerationJob>
     */
    public function enqueueEpisodeScripts(User $user, VideoSeries $series, ?array $partNumbers = null): array
    {
        $this->assertHasGeminiKey($user);
        $projects = $this->ensureEpisodeProjects($series);

        $requestedSet = $partNumbers !== null && $partNumbers !== []
            ? array_flip(array_map('intval', $partNumbers))
            : null;

        $jobs = [];
        foreach ($projects as $project) {
            $part = (int) $project->series_part_number;
            if ($requestedSet !== null && ! isset($requestedSet[$part])) {
                continue;
            }

            $hasScenes = $project->scenes()->exists();
            if ($requestedSet === null && $hasScenes) {
                continue;
            }

            if ($hasScenes && $requestedSet !== null) {
                $project->scenes()->delete();
                $project->forceFill(['progress_pct' => 0])->save();
            }

            $durationMinutes = (float) ($project->duration_minutes ?: $series->duration_per_episode);
            $job = GenerationJob::query()->create([
                'uuid' => (string) Str::uuid(),
                'project_id' => $project->id,
                'user_id' => $user->id,
                'type' => GenerationJobType::Script,
                'provider' => 'gemini',
                'model_slug' => 'gemini-flash-text',
                'payload' => [
                    'series_uuid' => $series->uuid,
                    'series_part_number' => $part,
                    'duration_minutes' => $durationMinutes,
                    'scene_count' => $this->scriptService->calculateSceneCount($durationMinutes),
                ],
                'status' => GenerationJobStatus::Queued,
                'idempotency_key' => sha1("series-script|{$user->id}|{$series->id}|{$project->id}|{$part}|".Str::uuid()),
            ]);

            GenerateScriptJob::dispatch($job->id);
            $jobs[] = $job;
        }

        return $jobs;
    }

    /**
     * Extend an existing series by appending more sequential Parts at the end.
     *
     * @return list<array<string, mixed>>
     */
    public function appendParts(User $user, VideoSeries $series, int $additionalCount): array
    {
        $currentCount = max(2, (int) $series->episode_count);
        $newTotal = min(50, $currentCount + max(1, $additionalCount));
        if ($newTotal <= $currentCount) {
            return is_array($series->outline) ? $series->outline : [];
        }

        $series->forceFill(['episode_count' => $newTotal])->save();

        return $this->generateOutline($user, $series, $currentCount + 1, $newTotal);
    }

    /**
     * @param  array<int, array<string, mixed>>  $existingByPart
     */
    private function buildPreviousDigest(array $existingByPart, int $beforePart): string
    {
        $lines = [];
        foreach ($existingByPart as $part => $item) {
            if ($part >= $beforePart) {
                continue;
            }
            $title = trim((string) ($item['title'] ?? ''));
            $summary = trim((string) ($item['summary'] ?? ''));
            $cliff = trim((string) ($item['cliffhanger'] ?? ''));
            $lines[] = "- Part {$part} ({$title}): {$summary}".($cliff !== '' ? " [Jembatan/Cliffhanger: {$cliff}]" : '');
        }

        return implode("\n", $lines);
    }

    /**
     * @param  mixed  $sourceAngles
     */
    private function formatAnglesContext(mixed $sourceAngles): string
    {
        if (! is_array($sourceAngles) || $sourceAngles === []) {
            return '';
        }

        $lines = [];
        foreach (array_values($sourceAngles) as $idx => $angle) {
            if (! is_array($angle)) {
                continue;
            }
            $num = $idx + 1;
            $title = trim((string) ($angle['title'] ?? ''));
            $perspective = trim((string) ($angle['perspective'] ?? ''));
            $hook = trim((string) ($angle['hook'] ?? ''));
            $lines[] = "Angle #{$num}: {$title} — {$perspective}".($hook !== '' ? " (Hook: {$hook})" : '');
        }

        return implode("\n", $lines);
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
