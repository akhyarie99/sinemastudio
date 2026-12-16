<?php

declare(strict_types=1);

namespace App\Services\Autopilot;

use App\Enums\ApiKeyProvider;
use App\Enums\AssetKind;
use App\Enums\AssetSource;
use App\Enums\ProjectStatus;
use App\Enums\ProjectType;
use App\Enums\ScheduleItemStatus;
use App\Enums\ScheduleStatus;
use App\Jobs\RunAutopilotItemJob;
use App\Models\Asset;
use App\Models\ContentSchedule;
use App\Models\ContentScheduleItem;
use App\Models\MotionPlan;
use App\Models\MotionStyle;
use App\Models\Niche;
use App\Models\Project;
use App\Models\Scene;
use App\Models\Shot;
use App\Models\User;
use App\Models\UserApiKey;
use App\Models\VisualStyle;
use App\Models\Voice;
use App\Providers\Ai\Contracts\ImageProvider;
use App\Providers\Ai\Contracts\TextProvider;
use App\Providers\Ai\Contracts\TtsProvider;
use App\Services\Keys\KeyPool;
use App\Services\Motion\MotionPlanSanitizer;
use App\Services\Render\RenderQuotaService;
use App\Services\Studio\ArabicTashkeelService;
use App\Services\Studio\AssetService;
use App\Services\Studio\CharacterDnaService;
use App\Services\Studio\ModerationService;
use App\Services\Studio\PromptTranslatorService;
use App\Services\Studio\StudioScriptService;
use App\Services\Visualizer\VisualizerSyncService;
use App\Services\YouTube\YouTubeDispatcherService;
use App\Services\YouTube\YouTubeSchedulerService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

final class AutopilotRunnerService
{
    public function __construct(
        private readonly KeyPool $keyPool,
        private readonly TextProvider $textProvider,
        private readonly TtsProvider $ttsProvider,
        private readonly ImageProvider $imageProvider,
        private readonly StudioScriptService $studioScriptService,
        private readonly CharacterDnaService $characterDnaService,
        private readonly PromptTranslatorService $promptTranslator,
        private readonly ModerationService $moderation,
        private readonly AssetService $assetService,
        private readonly VisualizerSyncService $visualizerSyncService,
        private readonly AutopilotQualityService $qualityService,
        private readonly AutopilotFfmpegRenderer $ffmpegRenderer,
        private readonly AutopilotNotificationService $notifications,
        private readonly RenderQuotaService $renderQuotaService,
        private readonly MotionPlanSanitizer $motionSanitizer,
        private readonly ArabicTashkeelService $arabicTashkeel,
        private readonly YouTubeSchedulerService $youtubeScheduler,
        private readonly YouTubeDispatcherService $youtubeDispatcher,
    ) {
    }

    /**
     * Dispatch the next pending due item for every active schedule that does not already have a running item.
     */
    public function dispatchDueItems(?int $userId = null, bool $forceAllPending = false): int
    {
        $lookaheadHours = (int) config('studio.autopilot.lookahead_hours', 24);
        $cutoff = now()->addHours($lookaheadHours);

        $schedulesQuery = ContentSchedule::query()->where('status', ScheduleStatus::Active);
        if ($userId !== null) {
            $schedulesQuery->where('user_id', $userId);
        }

        $dispatched = 0;

        foreach ($schedulesQuery->get() as $schedule) {
            $item = DB::transaction(function () use ($schedule, $cutoff, $forceAllPending): ?ContentScheduleItem {
                $busyExists = ContentScheduleItem::query()
                    ->where('schedule_id', $schedule->id)
                    ->whereIn('status', [
                        ScheduleItemStatus::Generating,
                        ScheduleItemStatus::QaChecking,
                        ScheduleItemStatus::Rendering,
                    ])
                    ->exists();

                if ($busyExists) {
                    return null;
                }

                $nextQuery = ContentScheduleItem::query()
                    ->where('schedule_id', $schedule->id)
                    ->where('status', ScheduleItemStatus::Pending)
                    ->orderBy('position')
                    ->orderBy('scheduled_for');

                if (! $forceAllPending) {
                    $nextQuery->where('scheduled_for', '<=', $cutoff);
                }

                /** @var ContentScheduleItem|null $candidate */
                $candidate = $nextQuery->lockForUpdate()->first();
                if ($candidate === null) {
                    return null;
                }

                $candidate->forceFill([
                    'status' => ScheduleItemStatus::Generating,
                    'current_step' => 'Menyiapkan antrean autopilot...',
                    'error_message' => null,
                ])->save();

                $schedule->forceFill(['last_dispatched_at' => now()])->save();

                return $candidate;
            });

            if ($item !== null) {
                RunAutopilotItemJob::dispatch($item->id, $forceAllPending, false);
                $dispatched++;
            } else {
                $this->refreshScheduleCompletion($schedule);
            }
        }

        return $dispatched;
    }

    /**
     * Automatically resume items paused in `awaiting_quota` once daily free render quota resets at 00:00 WIB.
     */
    public function resumeAwaitingQuotaItems(): int
    {
        $resumed = 0;

        $items = ContentScheduleItem::query()
            ->with('user')
            ->where('status', ScheduleItemStatus::AwaitingQuota)
            ->orderBy('scheduled_for')
            ->get();

        foreach ($items as $item) {
            if ($this->renderQuotaService->remainingFreeToday($item->user) <= 0 && ! $item->use_credit_if_quota_empty) {
                continue;
            }

            $item->forceFill([
                'status' => ScheduleItemStatus::Rendering,
                'current_step' => 'Kuota render tersedia — merender MP4 FFmpeg...',
                'error_message' => null,
            ])->save();

            RunAutopilotItemJob::dispatch($item->id, false, true);
            $resumed++;
        }

        return $resumed;
    }

    public function approveAndRender(ContentScheduleItem $item, bool $allowCreditFallback = false): ContentScheduleItem
    {
        if ($allowCreditFallback) {
            $item->use_credit_if_quota_empty = true;
        }

        if ($item->project_type === ProjectType::Video) {
            $item->forceFill([
                'status' => ScheduleItemStatus::Rendering,
                'current_step' => 'Disetujui user — merender MP4 di server FFmpeg...',
                'error_message' => null,
            ])->save();

            RunAutopilotItemJob::dispatch($item->id, false, true);

            return $item->refresh();
        }

        $item->forceFill([
            'status' => ScheduleItemStatus::Ready,
            'current_step' => 'Disetujui & siap diunduh / dibuka di Studio.',
            'completed_at' => now(),
            'notified_at' => now(),
        ])->save();

        $this->refreshScheduleCompletion($item->schedule);

        return $item->refresh();
    }

    public function executeItem(ContentScheduleItem $item, bool $forceChain = false, bool $renderOnly = false): void
    {
        $item->load(['schedule', 'user', 'project']);
        $user = $item->user;

        try {
            if ($renderOnly && $item->project !== null && $item->project_type === ProjectType::Video) {
                $this->finalizeVideoOutput($item, $user, $item->project, true);
                $this->advanceQueue($item, $forceChain);

                return;
            }

            $project = $this->ensureProjectExists($item, $user);

            match ($item->project_type) {
                ProjectType::Voice => $this->produceVoiceProject($item, $user, $project),
                ProjectType::Video => $this->produceVideoProject($item, $user, $project),
                ProjectType::Motion => $this->produceMotionProject($item, $user, $project),
                ProjectType::Visualizer => $this->produceVisualizerProject($item, $user, $project),
            };

            $item->forceFill([
                'status' => ScheduleItemStatus::QaChecking,
                'current_step' => 'Memeriksa kualitas audio, teks & visual (QA)...',
            ])->save();

            $qa = $this->qualityService->inspect($project->refresh());

            // Auto-retry any missing Video AI scene/shot up to 1 extra pass before pausing/failing.
            if (! $qa['passed'] && $item->project_type === ProjectType::Video) {
                $this->repairMissingVideoAssets($item, $user, $project, $qa['failed_scene_ids'], $qa['failed_shot_ids']);
                $qa = $this->qualityService->inspect($project->refresh());
            }

            $item->forceFill(['qa_report' => $qa])->save();

            if (! $qa['passed']) {
                $item->forceFill([
                    'status' => ScheduleItemStatus::Failed,
                    'current_step' => 'QA mendeteksi aset tidak lengkap.',
                    'error_message' => $qa['summary'],
                    'notified_at' => now(),
                ])->save();
                $this->notifications->notifyAttention($item, $qa['summary']);
                $this->advanceQueue($item, $forceChain);

                return;
            }

            if ($qa['needs_manual_browser_render']) {
                $item->forceFill([
                    'status' => ScheduleItemStatus::AwaitingReview,
                    'current_step' => 'QA lolos — siap dirender / tinjau di Studio.',
                    'notified_at' => now(),
                ])->save();
                $this->notifications->notifyReadyForReview($item);
                $this->advanceQueue($item, $forceChain);

                return;
            }

            if ($item->project_type === ProjectType::Voice) {
                if ($item->auto_render) {
                    $item->forceFill([
                        'status' => ScheduleItemStatus::Ready,
                        'current_step' => 'QA lolos — Audio .WAV siap download.',
                        'completed_at' => now(),
                        'notified_at' => now(),
                    ])->save();
                    $this->notifications->notifyCompleted($item);
                } else {
                    $item->forceFill([
                        'status' => ScheduleItemStatus::AwaitingReview,
                        'current_step' => 'QA lolos — menunggu persetujuan review Anda.',
                        'notified_at' => now(),
                    ])->save();
                    $this->notifications->notifyReadyForReview($item);
                }

                $this->advanceQueue($item, $forceChain);

                return;
            }

            // Video AI passed QA
            if ($item->auto_render) {
                $this->finalizeVideoOutput($item, $user, $project, false);
            } else {
                $item->forceFill([
                    'status' => ScheduleItemStatus::AwaitingReview,
                    'current_step' => 'QA lolos — menunggu konfirmasi Anda untuk render MP4.',
                    'notified_at' => now(),
                ])->save();
                $this->notifications->notifyReadyForReview($item);
            }

            $this->advanceQueue($item, $forceChain);
        } catch (Throwable $e) {
            Log::warning('Autopilot item failed: '.$e->getMessage(), [
                'item_id' => $item->id,
                'project_type' => $item->project_type->value,
            ]);

            $item->forceFill([
                'status' => ScheduleItemStatus::Failed,
                'current_step' => 'Terhenti karena kendala.',
                'error_message' => $e->getMessage(),
                'notified_at' => now(),
            ])->save();

            $this->notifications->notifyAttention($item, $e->getMessage());
            $this->advanceQueue($item, $forceChain);
        }
    }

    /**
     * Generate topic ideas with AI or evenly expand across 7 / 30 days.
     *
     * @return list<string>
     */
    public function expandTopicsForCount(User $user, string $baseTopic, int $count, string $languageCode): array
    {
        $schema = [
            'type' => 'object',
            'required' => ['topics'],
            'properties' => [
                'topics' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                ],
            ],
        ];

        $system = "Perencana kalender konten media sosial. Buat tepat {$count} topik episode unik & menarik dalam bahasa {$languageCode} "
            ."berdasarkan tema utama berikut, setiap topik 5-14 kata dan siap langsung diproduksi per hari tanpa duplikasi.";
        $userPrompt = "Tema utama: {$baseTopic}\nJumlah jadwal: {$count} episode.";

        $res = $this->keyPool->runWithRotation(
            $user,
            ApiKeyProvider::Gemini,
            fn (UserApiKey $key): array => $this->textProvider->generateJson($system, $userPrompt, $schema, $key),
        );

        /** @var list<mixed> $raw */
        $raw = is_array($res['topics'] ?? null) ? $res['topics'] : [];
        $out = [];
        foreach ($raw as $line) {
            $clean = trim((string) $line);
            if ($clean !== '') {
                $out[] = Str::limit($clean, 290, '');
            }
        }

        while (count($out) < $count) {
            $n = count($out) + 1;
            $out[] = Str::limit("{$baseTopic} (Episode #{$n})", 290, '');
        }

        return array_slice($out, 0, $count);
    }

    private function ensureProjectExists(ContentScheduleItem $item, User $user): Project
    {
        if ($item->project !== null) {
            return $item->project;
        }

        $voiceId = $item->voice_id ?? Voice::query()->where('is_active', true)->value('id');
        $nicheId = $item->niche_id ?? Niche::query()->where('is_active', true)->value('id');
        $styleId = $item->visual_style_id ?? VisualStyle::query()->where('is_active', true)->value('id');
        $motionStyleId = $item->motion_style_id ?? MotionStyle::query()->where('is_active', true)->value('id');

        $project = Project::query()->create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $user->id,
            'type' => $item->project_type,
            'title' => Str::limit($item->topic, 120, ''),
            'topic' => $item->topic,
            'language_code' => $item->language_code,
            'duration_minutes' => $item->duration_minutes,
            'aspect_ratio' => $item->aspect_ratio,
            'niche_id' => $item->project_type === ProjectType::Video ? $nicheId : null,
            'visual_style_id' => $item->project_type === ProjectType::Video ? $styleId : null,
            'motion_style_id' => $item->project_type === ProjectType::Motion ? $motionStyleId : null,
            'voice_id' => $voiceId,
            'voice_style_note' => $item->tone,
            'status' => ProjectStatus::Draft,
            'progress_pct' => 0,
        ]);

        $item->forceFill(['project_id' => $project->id])->save();

        return $project;
    }

    private function produceVoiceProject(ContentScheduleItem $item, User $user, Project $project): void
    {
        $existingSettings = $project->render_settings ?? [];
        $existingUuid = trim((string) ($existingSettings['voice_audio_asset_uuid'] ?? ''));
        $existingAsset = $existingUuid !== '' ? Asset::query()->where('uuid', $existingUuid)->first() : null;
        if ($existingAsset !== null && Storage::disk($existingAsset->disk)->exists($existingAsset->path) && (int) $existingAsset->size_bytes > 500) {
            $this->updateStep($item, 'Audio .WAV sudah ada — melanjutkan ke QA...');
            $item->forceFill(['output_asset_id' => $existingAsset->id])->save();

            return;
        }

        $minutes = max(0.5, (float) $item->duration_minutes);
        $targetWords = max(80, (int) round($minutes * 130));
        $tone = trim((string) ($item->tone ?? ''));

        $this->updateStep($item, 'Menulis naskah cerita VO...');
        $this->moderation->assertSafe($item->topic, $user, 'autopilot_voice');

        $schema = [
            'type' => 'object',
            'required' => ['title', 'narration'],
            'properties' => [
                'title' => ['type' => 'string'],
                'narration' => ['type' => 'string'],
            ],
        ];
        $arabicRule = ArabicTashkeelService::promptInstruction($item->language_code, $item->topic.' '.$tone);
        $system = "Penulis naskah voice over berpengalaman. Bahasa: {$item->language_code}. "
            .($tone !== '' ? "Nuansa: {$tone}. " : '')
            .$arabicRule
            ."Tulis narasi mengalir alami tanpa label adegan, target panjang ±{$targetWords} kata ({$minutes} menit).";
        $res = $this->keyPool->runWithRotation(
            $user,
            ApiKeyProvider::Gemini,
            fn (UserApiKey $key): array => $this->textProvider->generateJson($system, "Topik: {$item->topic}", $schema, $key),
        );

        $title = trim((string) ($res['title'] ?? $item->topic));
        $narration = trim((string) ($res['narration'] ?? ''));
        if (ArabicTashkeelService::needsTashkeel($narration)) {
            $narration = $this->arabicTashkeel->vocalize($user, $narration);
        }
        $narration = ArabicTashkeelService::formatMultilingualLines($narration);

        $this->updateStep($item, 'Menyintesis audio VO (.WAV)...');
        $voice = Voice::query()->findOrFail((int) ($project->voice_id ?? Voice::query()->value('id')));
        $audio = $this->keyPool->runWithRotation(
            $user,
            ApiKeyProvider::Gemini,
            fn (UserApiKey $key) => $this->ttsProvider->synthesize($narration, $voice, $tone ?: null, $item->language_code, $key),
        );

        $asset = $this->assetService->storeBytes(
            user: $user,
            bytes: $audio->bytes,
            kind: AssetKind::Audio,
            source: AssetSource::Tts,
            mime: $audio->mime,
            extension: $audio->extension,
            project: $project,
            durationMs: $audio->durationMs,
        );

        $project->forceFill([
            'title' => $title !== '' ? $title : $project->title,
            'status' => ProjectStatus::Rendered,
            'progress_pct' => 100,
            'seo' => $this->defaultSeo($title, $narration, $item->topic),
            'render_settings' => array_merge($project->render_settings ?? [], [
                'voice_script' => $narration,
                'voice_audio_asset_id' => $asset->id,
                'voice_audio_asset_uuid' => $asset->uuid,
                'voice_audio_duration_ms' => $audio->durationMs,
            ]),
        ])->save();

        $item->forceFill(['output_asset_id' => $asset->id])->save();
    }

    private function produceVideoProject(ContentScheduleItem $item, User $user, Project $project): void
    {
        $this->moderation->assertSafe($item->topic, $user, 'autopilot_video');

        $project->load(['scenes.voiceAsset', 'scenes.shots.imageAsset', 'scenes.shots.userAsset', 'visualStyle', 'niche']);

        if ($project->scenes->isEmpty()) {
            // 1. Angles
            $this->updateStep($item, 'Menyusun sudut pandang cerita (Angles)...');
            $anglesSchema = [
                'type' => 'object',
                'required' => ['angles'],
                'properties' => [
                    'angles' => [
                        'type' => 'array',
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
            $anglesRes = $this->keyPool->runWithRotation(
                $user,
                ApiKeyProvider::Gemini,
                fn (UserApiKey $key): array => $this->textProvider->generateJson(
                    "Sutradara konten video. Buat 3 sudut pandang cerita berbahasa {$project->language_code}.",
                    "Topik: {$item->topic}",
                    $anglesSchema,
                    $key,
                ),
            );
            /** @var list<array<string, mixed>> $angles */
            $angles = is_array($anglesRes['angles'] ?? null) ? $anglesRes['angles'] : [];
            $chosen = $angles[0] ?? ['title' => $item->topic, 'perspective' => 'Naratif Sinematik', 'hook' => $item->topic];
            $project->forceFill([
                'angles' => $angles,
                'chosen_angle' => $chosen,
                'title' => trim((string) ($chosen['title'] ?? $item->topic)) ?: $project->title,
            ])->save();

            // 2. Scenes + Shots script
            $this->updateStep($item, 'Menulis naskah & prompt visual per adegan...');
            $minutes = max(0.5, (float) $item->duration_minutes);
            $totalScenes = max(2, min(20, $this->studioScriptService->calculateSceneCount($minutes)));
            $wordsPerScene = max(30, (int) round(($minutes * 130) / $totalScenes));
            $scriptSchema = [
                'type' => 'object',
                'required' => ['scenes'],
                'properties' => [
                    'scenes' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'required' => ['title', 'narration', 'shots'],
                            'properties' => [
                                'title' => ['type' => 'string'],
                                'narration' => ['type' => 'string'],
                                'emotion_note' => ['type' => 'string'],
                                'shots' => [
                                    'type' => 'array',
                                    'items' => [
                                        'type' => 'object',
                                        'required' => ['title', 'image_prompt'],
                                        'properties' => [
                                            'title' => ['type' => 'string'],
                                            'image_prompt' => ['type' => 'string'],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'seo_description' => ['type' => 'string'],
                    'seo_tags' => ['type' => 'array', 'items' => ['type' => 'string']],
                ],
            ];
            $nicheName = $project->niche !== null ? $project->niche->name : 'Umum';
            $styleName = $project->visualStyle !== null ? $project->visualStyle->name : 'Sinematik Realistis';
            $arabicRule = ArabicTashkeelService::promptInstruction($project->language_code, $nicheName.' '.$item->topic);
            $scriptRes = $this->keyPool->runWithRotation(
                $user,
                ApiKeyProvider::Gemini,
                fn (UserApiKey $key): array => $this->textProvider->generateJson(
                    "Penulis naskah video pendek/dokumenter. Niche: {$nicheName}. Gaya visual: {$styleName}. "
                    .$arabicRule
                    ."Judul: {$project->title}. Buat tepat {$totalScenes} adegan (±{$wordsPerScene} kata/adegan) bahasa {$project->language_code}, "
                    .'setiap adegan WAJIB punya 4 shot dengan prompt gambar deskriptif.',
                    "Topik: {$item->topic}",
                    $scriptSchema,
                    $key,
                ),
            );

            /** @var list<array<string, mixed>> $rawScenes */
            $rawScenes = is_array($scriptRes['scenes'] ?? null) ? $scriptRes['scenes'] : [];
            $uniqueScenes = $this->studioScriptService->ensureUniqueSceneTitles($rawScenes);

            DB::transaction(function () use ($project, $uniqueScenes, $scriptRes): void {
                $project->scenes()->delete();
                foreach ($uniqueScenes as $idx => $sData) {
                    $scene = Scene::query()->create([
                        'project_id' => $project->id,
                        'position' => $idx + 1,
                        'title' => (string) ($sData['title'] ?? 'Adegan '.($idx + 1)),
                        'narration' => ArabicTashkeelService::formatMultilingualLines((string) ($sData['narration'] ?? '')),
                        'emotion_note' => (string) ($sData['emotion_note'] ?? ''),
                        'voice_status' => 'pending',
                    ]);
                    $shots = is_array($sData['shots'] ?? null) ? array_slice($sData['shots'], 0, 4) : [];
                    if ($shots === []) {
                        $shots = [['title' => 'Shot 1', 'image_prompt' => $scene->narration]];
                    }
                    foreach ($shots as $sIdx => $shData) {
                        Shot::query()->create([
                            'scene_id' => $scene->id,
                            'position' => $sIdx + 1,
                            'title' => (string) ($shData['title'] ?? 'Shot '.($sIdx + 1)),
                            'image_prompt' => (string) ($shData['image_prompt'] ?? $scene->narration),
                            'image_status' => 'pending',
                            'camera_effect' => $sIdx % 2 === 0 ? 'zoom_in' : 'pan_right',
                        ]);
                    }
                }
                $project->forceFill([
                    'status' => ProjectStatus::Scripted,
                    'progress_pct' => 40,
                    'seo' => [
                        'title' => $project->title,
                        'description' => (string) ($scriptRes['seo_description'] ?? $project->title),
                        'tags' => is_array($scriptRes['seo_tags'] ?? null) ? $scriptRes['seo_tags'] : ['StudioProduksi', 'VideoAI'],
                    ],
                ])->save();
            });

            // Apply lightweight character DNA consistency if absent
            if (empty($project->character_dna)) {
                $this->characterDnaService->applyToProject($project, [
                    'name' => 'Tokoh Utama',
                    'details' => $styleName,
                ]);
            }

            $project->load(['scenes.voiceAsset', 'scenes.shots.imageAsset', 'scenes.shots.userAsset', 'visualStyle']);
        } else {
            $this->updateStep($item, "Melanjutkan proyek yang sudah ada ({$project->scenes->count()} adegan)...");
        }

        // 3. Generate ONLY missing Scene VO + missing Shot Images (Smart Resume)
        $voice = Voice::query()->findOrFail((int) ($project->voice_id ?? Voice::query()->value('id')));

        $totalScenesCount = $project->scenes->count();
        foreach ($project->scenes as $idx => $scene) {
            $num = $idx + 1;

            $voiceExists = $scene->voiceAsset !== null
                && Storage::disk($scene->voiceAsset->disk)->exists($scene->voiceAsset->path)
                && (int) $scene->voiceAsset->size_bytes > 500;

            if (! $voiceExists) {
                $this->updateStep($item, "Membuat VO adegan {$num}/{$totalScenesCount}...");
                $this->generateSceneVoice($user, $project, $scene, $voice);
            }

            foreach ($scene->shots as $shot) {
                $shotImageOk = ($shot->imageAsset !== null && Storage::disk($shot->imageAsset->disk)->exists($shot->imageAsset->path))
                    || ($shot->userAsset !== null && Storage::disk($shot->userAsset->disk)->exists($shot->userAsset->path));

                if ($shotImageOk) {
                    continue;
                }

                $this->updateStep($item, "Melanjutkan gambar adegan {$num}/{$totalScenesCount} shot #{$shot->position}...");
                if (! app()->runningUnitTests()) {
                    usleep(1_000_000);
                }
                $this->generateShotImage($user, $project, $shot);
            }
        }

        $project->forceFill(['status' => ProjectStatus::Assets, 'progress_pct' => 85])->save();
    }

    private function produceMotionProject(ContentScheduleItem $item, User $user, Project $project): void
    {
        $this->moderation->assertSafe($item->topic, $user, 'autopilot_motion');
        $this->updateStep($item, 'Menulis naskah Motion...');
        $minutes = max(0.5, min(3.0, (float) $item->duration_minutes));
        $targetWords = max(65, (int) round($minutes * 127));

        $scriptSchema = [
            'type' => 'object',
            'required' => ['title', 'narration'],
            'properties' => [
                'title' => ['type' => 'string'],
                'narration' => ['type' => 'string'],
            ],
        ];
        $motionArabicRule = ArabicTashkeelService::promptInstruction($project->language_code, $item->topic);
        $res = $this->keyPool->runWithRotation(
            $user,
            ApiKeyProvider::Gemini,
            fn (UserApiKey $key): array => $this->textProvider->generateJson(
                "Penulis naskah animasi Motion pendek bahasa {$project->language_code}. {$motionArabicRule}Target ±{$targetWords} kata.",
                "Topik: {$item->topic}",
                $scriptSchema,
                $key,
            ),
        );
        $title = trim((string) ($res['title'] ?? $item->topic));
        $narration = trim((string) ($res['narration'] ?? ''));
        if (ArabicTashkeelService::needsTashkeel($narration)) {
            $narration = $this->arabicTashkeel->vocalize($user, $narration);
        }
        $narration = ArabicTashkeelService::formatMultilingualLines($narration);

        $this->updateStep($item, 'Membuat audio VO Motion (.WAV)...');
        $voice = Voice::query()->findOrFail((int) ($project->voice_id ?? Voice::query()->value('id')));
        $audio = $this->keyPool->runWithRotation(
            $user,
            ApiKeyProvider::Gemini,
            fn (UserApiKey $key) => $this->ttsProvider->synthesize($narration, $voice, $item->tone, $project->language_code, $key),
        );
        $asset = $this->assetService->storeBytes(
            user: $user,
            bytes: $audio->bytes,
            kind: AssetKind::Audio,
            source: AssetSource::Tts,
            mime: $audio->mime,
            extension: $audio->extension,
            project: $project,
            durationMs: $audio->durationMs,
        );

        $this->updateStep($item, 'Menyusun Scene Plan Motion...');
        $rawPlan = $this->keyPool->runWithRotation(
            $user,
            ApiKeyProvider::Gemini,
            fn (UserApiKey $key): array => $this->textProvider->generateJson(
                'Sutradara animasi Motion. Pecah naskah ke adegan 3000-7000ms dengan aktor & latar preset [kantor, taman, langit_malam, ruang_tamu, studio_minimal].',
                $narration,
                MotionPlanSanitizer::schema(),
                $key,
            ),
        );

        $renderer = $project->motionStyle !== null ? $project->motionStyle->renderer : 'stickman';
        $orientation = $project->aspect_ratio === '16:9' ? '16:9' : '9:16';
        $sanitized = $this->motionSanitizer->sanitize(
            raw: $rawPlan,
            styleRenderer: $renderer,
            orientation: $orientation,
            audioDurationMs: $audio->durationMs,
        );

        MotionPlan::query()->updateOrCreate(
            ['project_id' => $project->id],
            [
                'audio_asset_id' => $asset->id,
                'audio_duration_ms' => $audio->durationMs,
                'plan' => $sanitized['plan'],
                'auto_fix_log' => $sanitized['fixes'],
                'version' => 1,
            ],
        );

        $project->forceFill([
            'title' => $title ?: $project->title,
            'status' => ProjectStatus::Assets,
            'progress_pct' => 90,
            'aspect_ratio' => $orientation,
            'seo' => $this->defaultSeo($title, $narration, $item->topic),
            'render_settings' => array_merge($project->render_settings ?? [], [
                'motion_script' => $narration,
            ]),
        ])->save();

        $item->forceFill(['output_asset_id' => $asset->id])->save();
    }

    private function produceVisualizerProject(ContentScheduleItem $item, User $user, Project $project): void
    {
        $this->produceVoiceProject($item, $user, $project);
        $project->refresh();
        $settings = $project->render_settings ?? [];
        $narration = trim((string) ($settings['voice_script'] ?? ''));
        $assetUuid = (string) ($settings['voice_audio_asset_uuid'] ?? '');
        $durMs = (int) ($settings['voice_audio_duration_ms'] ?? 60000);

        $this->updateStep($item, 'Menyinkronkan LRC lirik Visualizer...');
        $lines = preg_split('/(?<=[.!?])\s+|\R+/u', $narration, -1, PREG_SPLIT_NO_EMPTY) ?: [$narration];
        $lrcLines = [];
        $durSec = max(5.0, $durMs / 1000);
        $stepSec = $durSec / max(1, count($lines));

        foreach ($lines as $i => $line) {
            $t = $i * $stepSec;
            $mm = str_pad((string) floor($t / 60), 2, '0', STR_PAD_LEFT);
            $ss = str_pad(number_format($t - floor($t / 60) * 60, 2, '.', ''), 5, '0', STR_PAD_LEFT);
            $lrcLines[] = "[{$mm}:{$ss}] ".trim($line);
        }

        // Optional AI alignment via Gemini audio if non-test & file exists
        if (! app()->runningUnitTests() && $assetUuid !== '') {
            $asset = Asset::query()->where('uuid', $assetUuid)->first();
            if ($asset !== null) {
                try {
                    $wavBytes = (string) \Illuminate\Support\Facades\Storage::disk($asset->disk)->get($asset->path);
                    $aligned = $this->visualizerSyncService->syncWithGemini($user, base64_encode($wavBytes), 'align', $project->language_code, $lines);
                    if ($aligned !== []) {
                        $aiLrc = [];
                        foreach ($aligned as $row) {
                            $aiLrc[] = '['.(string) ($row['time'] ?? '00:00.0').'] '.trim((string) ($row['text'] ?? ''));
                        }
                        $lrcLines = $aiLrc;
                    }
                } catch (Throwable $e) {
                    Log::info('Visualizer autopilot Gemini align fallback to even timestamps: '.$e->getMessage());
                }
            }
        }

        $project->forceFill([
            'status' => ProjectStatus::Assets,
            'progress_pct' => 90,
            'render_settings' => array_merge($settings, [
                'visualizer_state' => [
                    'tt1' => $project->title,
                    'tt2' => '',
                    'tm' => 'intro',
                    'lyr' => implode("\n", $lrcLines),
                    'rs' => $project->aspect_ratio === '9:16' ? '1080x1920' : '1280x720',
                ],
            ]),
        ])->save();
    }

    /**
     * @param  list<int>  $failedSceneIds
     * @param  list<int>  $failedShotIds
     */
    private function repairMissingVideoAssets(
        ContentScheduleItem $item,
        User $user,
        Project $project,
        array $failedSceneIds,
        array $failedShotIds,
    ): void {
        if ($failedSceneIds === [] && $failedShotIds === []) {
            return;
        }

        $this->updateStep($item, 'QA memperbaiki bagian VO/gambar yang belum lengkap...');
        $voice = Voice::query()->findOrFail((int) ($project->voice_id ?? Voice::query()->value('id')));

        foreach ($failedSceneIds as $sceneId) {
            $scene = Scene::query()->find($sceneId);
            if ($scene !== null) {
                $this->generateSceneVoice($user, $project, $scene, $voice);
            }
        }

        foreach ($failedShotIds as $shotId) {
            $shot = Shot::query()->with('scene')->find($shotId);
            if ($shot !== null) {
                $this->generateShotImage($user, $project, $shot);
            }
        }
    }

    private function generateSceneVoice(User $user, Project $project, Scene $scene, Voice $voice): void
    {
        try {
            $audio = $this->keyPool->runWithRotation(
                $user,
                ApiKeyProvider::Gemini,
                fn (UserApiKey $key) => $this->ttsProvider->synthesize($scene->narration, $voice, $project->voice_style_note, $project->language_code, $key),
            );
            $asset = $this->assetService->storeBytes(
                user: $user,
                bytes: $audio->bytes,
                kind: AssetKind::Audio,
                source: AssetSource::Tts,
                mime: $audio->mime,
                extension: $audio->extension,
                project: $project,
                durationMs: $audio->durationMs,
            );
            $scene->forceFill([
                'voice_asset_id' => $asset->id,
                'voice_duration_ms' => $audio->durationMs,
                'voice_status' => 'ready',
                'last_error' => null,
            ])->save();
        } catch (Throwable $e) {
            $scene->forceFill([
                'voice_status' => 'failed',
                'last_error' => $e->getMessage(),
            ])->save();
        }
    }

    private function generateShotImage(User $user, Project $project, Shot $shot): void
    {
        try {
            $promptEn = $this->promptTranslator->ensureEnglishPrompt($user, $project, $shot, $project->aspect_ratio);
            $image = $this->keyPool->runWithRotation(
                $user,
                ApiKeyProvider::Cloudflare,
                fn (UserApiKey $key) => $this->imageProvider->generate($promptEn, $project->aspect_ratio, null, $key),
            );
            $asset = $this->assetService->storeBytes(
                user: $user,
                bytes: $image->bytes,
                kind: AssetKind::Image,
                source: AssetSource::Cloudflare,
                mime: $image->mime,
                extension: $image->extension,
                project: $project,
                width: $image->width,
                height: $image->height,
            );
            $shot->forceFill([
                'image_asset_id' => $asset->id,
                'image_status' => 'ready',
                'last_error' => null,
            ])->save();
        } catch (Throwable $e) {
            $shot->forceFill([
                'image_status' => 'failed',
                'last_error' => $e->getMessage(),
            ])->save();
        }
    }

    private function finalizeVideoOutput(ContentScheduleItem $item, User $user, Project $project, bool $forceAllowQuotaOverride): void
    {
        $this->updateStep($item, 'Merender video MP4 di server FFmpeg...');
        $renderResult = $this->ffmpegRenderer->renderVideoProject(
            $user,
            $project,
            $forceAllowQuotaOverride || $item->use_credit_if_quota_empty,
        );

        if (! $renderResult['rendered']) {
            $item->forceFill([
                'status' => ScheduleItemStatus::AwaitingQuota,
                'current_step' => 'Menunggu kuota render gratis harian (reset 00:00 WIB) atau persetujuan kredit.',
                'notified_at' => now(),
            ])->save();
            $this->notifications->notifyAttention($item, 'Kuota render gratis harian penuh — menunggu reset 00:00 WIB atau konfirmasi 14 kredit.');

            return;
        }

        $asset = $renderResult['asset'];
        $item->forceFill([
            'status' => ScheduleItemStatus::Ready,
            'output_asset_id' => $asset?->id,
            'current_step' => 'Video MP4 selesai dirender & siap download.',
            'completed_at' => now(),
            'notified_at' => now(),
        ])->save();

        $this->notifications->notifyCompleted($item);

        try {
            $ytJob = $this->youtubeScheduler->enqueueFromAutopilotItem($item);
            if ($ytJob !== null) {
                $this->youtubeDispatcher->dispatchDue($user->id);
            }
        } catch (Throwable $e) {
            Log::warning("Autopilot YouTube auto-enqueue skipped for item #{$item->id}: ".$e->getMessage());
        }
    }

    private function advanceQueue(ContentScheduleItem $item, bool $forceChain): void
    {
        $schedule = $item->schedule;
        $this->refreshScheduleCompletion($schedule);
        $this->dispatchDueItems($item->user_id, $forceChain);
    }

    private function refreshScheduleCompletion(ContentSchedule $schedule): void
    {
        $hasRemaining = ContentScheduleItem::query()
            ->where('schedule_id', $schedule->id)
            ->whereIn('status', [
                ScheduleItemStatus::Pending,
                ScheduleItemStatus::Generating,
                ScheduleItemStatus::QaChecking,
                ScheduleItemStatus::AwaitingReview,
                ScheduleItemStatus::AwaitingQuota,
                ScheduleItemStatus::Rendering,
            ])
            ->exists();

        if (! $hasRemaining && $schedule->status === ScheduleStatus::Active) {
            $schedule->forceFill(['status' => ScheduleStatus::Completed])->save();
        }
    }

    private function updateStep(ContentScheduleItem $item, string $step): void
    {
        $item->forceFill(['current_step' => Str::limit($step, 118, '')])->save();
    }

    /**
     * @return array<string, mixed>
     */
    private function defaultSeo(string $title, string $narration, string $topic): array
    {
        return [
            'title' => $title,
            'description' => Str::limit(trim($narration ?: $topic), 220, '...'),
            'tags' => ['SinemaStudio', 'KontenOtomatis', 'Storytelling'],
        ];
    }

    /**
     * Build a list of scheduled timestamps across N days starting at a given date & daily time.
     *
     * @return list<CarbonImmutable>
     */
    public static function buildDailySlots(string $startDate, string $timeHm, int $count, string $timezone = 'Asia/Jakarta'): array
    {
        $base = CarbonImmutable::parse("{$startDate} {$timeHm}", $timezone);
        $slots = [];
        for ($i = 0; $i < $count; $i++) {
            $slots[] = $base->addDays($i)->utc();
        }

        return $slots;
    }
}
