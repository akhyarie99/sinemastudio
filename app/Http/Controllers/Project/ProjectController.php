<?php

declare(strict_types=1);

namespace App\Http\Controllers\Project;

use App\Enums\ProjectStatus;
use App\Enums\ProjectType;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Storage\GoogleDriveController;
use App\Models\Asset;
use App\Models\MotionPlan;
use App\Models\MotionStyle;
use App\Models\Niche;
use App\Models\Project;
use App\Models\Scene;
use App\Models\Shot;
use App\Models\User;
use App\Models\VisualStyle;
use App\Models\Voice;
use App\Services\Ad\AdStudioService;
use App\Services\Podcast\PodcastStudioService;
use App\Services\Studio\ArabicTashkeelService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class ProjectController extends Controller
{
    /** @var list<string> */
    public const DEFAULT_CATEGORIES = [
        'Islami',
        'Edukasi',
        'Horor',
        'Iklan',
        'Musik Relaksasi',
        'Podcast',
        'Cerita & Dongeng',
        'Berita & Opini',
        'Umum',
    ];

    public function page(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        $projects = Project::query()
            ->where('user_id', $user->id)
            ->with(['niche:id,slug,name', 'motionStyle:id,slug,name', 'series:id,uuid,title', 'assets:id,uuid,project_id,drive_file_id,drive_web_url,purged_from_vps_at'])
            ->withCount('scenes')
            ->latest('updated_at')
            ->get()
            ->map(function (Project $p): array {
                $archivedAsset = $p->assets->first(fn (Asset $a): bool => $a->isArchivedToDrive());
                $backedCount = $p->assets->filter(fn (Asset $a): bool => ! empty($a->drive_file_id))->count();

                return [
                    'uuid' => $p->uuid,
                    'type' => $p->type->value,
                    'title' => $p->title,
                    'category' => $p->category,
                    'duration_minutes' => $p->duration_minutes,
                    'progress_pct' => $p->progress_pct,
                    'scenes_count' => $p->scenes_count,
                    'updated_at' => $p->updated_at,
                    'niche' => $p->niche,
                    'motion_style' => $p->motionStyle,
                    'series_uuid' => $p->series?->uuid,
                    'series_title' => $p->series?->title,
                    'series_part_number' => $p->series_part_number,
                    'backed_up_count' => $backedCount,
                    'archived_asset_uuid' => $archivedAsset?->uuid,
                    'archived_drive_url' => $archivedAsset?->drive_web_url,
                ];
            })
            ->values();

        $driveStats = [
            'backed_up_count' => Asset::query()->where('user_id', $user->id)->whereNotNull('drive_file_id')->count(),
            'archived_count' => Asset::query()->where('user_id', $user->id)->whereNotNull('purged_from_vps_at')->count(),
            'on_vps_backed_count' => Asset::query()->where('user_id', $user->id)->whereNotNull('drive_file_id')->whereNull('purged_from_vps_at')->count(),
            'on_vps_unbacked_count' => Asset::query()->where('user_id', $user->id)->whereNull('drive_file_id')->whereNull('purged_from_vps_at')->count(),
        ];

        $categories = $projects
            ->pluck('category')
            ->filter(fn ($c): bool => is_string($c) && trim($c) !== '')
            ->merge(self::DEFAULT_CATEGORIES)
            ->unique()
            ->values()
            ->all();

        $baseLimit = (int) config('studio.storage.max_bytes_per_user', 2 * 1024 * 1024 * 1024);
        $effectiveLimit = $user->isAdmin() ? max($baseLimit, 50 * 1024 * 1024 * 1024) : $baseLimit;

        return Inertia::render('Projects', [
            'projects' => $projects,
            'categories' => $categories,
            'storage_used_bytes' => $user->storage_used_bytes,
            'storage_limit_bytes' => $effectiveLimit,
            'drive_connection' => GoogleDriveController::serializeConnection($user->driveConnection),
            'drive_stats' => $driveStats,
            'drive_oauth_ready' => ! empty(config('services.google.client_id')),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $categoryFilter = trim((string) $request->query('category', ''));

        $projects = Project::query()
            ->where('user_id', $user->id)
            ->when($categoryFilter === '__none__', fn ($q) => $q->whereNull('category'))
            ->when($categoryFilter !== '' && $categoryFilter !== '__none__', fn ($q) => $q->where('category', $categoryFilter))
            ->with(['niche:id,slug,name', 'motionStyle:id,slug,name'])
            ->withCount('scenes')
            ->latest('updated_at')
            ->get();

        return response()->json(['projects' => $projects]);
    }

    public function store(Request $request): JsonResponse
    {
        /** @var array{type: string, title?: string|null, category?: string|null, niche_slug?: string|null, motion_style_slug?: string|null, podcast_style?: string|null, ad_category?: string|null, topic?: string|null, language_code?: string|null, duration_minutes?: float|null, aspect_ratio?: string|null, source_project_uuid?: string|null} $validated */
        $validated = $request->validate([
            'type' => ['required', Rule::in(['video', 'motion', 'voice', 'visualizer', 'podcast', 'ad'])],
            'title' => ['nullable', 'string', 'max:200'],
            'category' => ['nullable', 'string', 'max:60'],
            'niche_slug' => ['nullable', 'string', 'max:60'],
            'motion_style_slug' => ['nullable', 'string', 'max:60'],
            'podcast_style' => ['nullable', Rule::in(['ngobrol_santai', 'tanya_jawab', 'debat_seru', 'kajian_islami', 'storytelling_duo'])],
            'ad_category' => ['nullable', Rule::in(AdStudioService::CATEGORIES)],
            'topic' => ['nullable', 'string', 'max:500'],
            'language_code' => ['nullable', 'string', 'max:8'],
            'duration_minutes' => ['nullable', 'numeric', 'min:0.5', 'max:30'],
            'aspect_ratio' => ['nullable', Rule::in(['16:9', '9:16', '1:1', '4:5', '4:3'])],
            'source_project_uuid' => ['nullable', 'uuid'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $type = ProjectType::from($validated['type']);

        $niche = ! empty($validated['niche_slug'])
            ? Niche::query()->where('slug', $validated['niche_slug'])->first()
            : null;
        $motionStyle = ! empty($validated['motion_style_slug'])
            ? MotionStyle::query()->where('slug', $validated['motion_style_slug'])->first()
            : ($type === ProjectType::Motion ? MotionStyle::query()->where('slug', 'stickman')->first() : null);

        $defaultStyle = VisualStyle::query()->where('slug', 'sinematik-realistis')->first();
        $defaultVoice = Voice::query()->where('slug', match ($type) {
            ProjectType::Motion, ProjectType::Podcast => 'dimas',
            ProjectType::Voice => 'nadia',
            default => 'bima',
        })->first();

        $topic = trim((string) ($validated['topic'] ?? ''));
        $title = trim((string) ($validated['title'] ?? ''));
        $renderSettings = null;
        $durationMinutes = $validated['duration_minutes'] ?? null;
        $languageCode = $validated['language_code'] ?? 'id';
        $aspectRatio = $validated['aspect_ratio'] ?? ($type === ProjectType::Motion ? '9:16' : '16:9');

        if ($type === ProjectType::Visualizer && ! empty($validated['source_project_uuid'])) {
            $source = Project::query()->where('uuid', $validated['source_project_uuid'])->firstOrFail();
            Gate::authorize('view', $source);

            $sourceSettings = $source->render_settings ?? [];
            $audioUuid = $sourceSettings['voice_audio_asset_uuid'] ?? null;
            $audioDurationMs = (int) ($sourceSettings['voice_audio_duration_ms'] ?? 0);
            $sourceScript = (string) ($sourceSettings['voice_script'] ?? $sourceSettings['motion_script'] ?? '');

            if ($audioUuid === null && $source->motionPlan !== null && $source->motionPlan->audio_asset_id !== null) {
                $motionAudio = Asset::query()->find($source->motionPlan->audio_asset_id);
                if ($motionAudio !== null && $motionAudio->user_id === $user->id) {
                    $audioUuid = $motionAudio->uuid;
                    $audioDurationMs = (int) ($motionAudio->duration_ms ?? $source->motionPlan->audio_duration_ms ?? 0);
                }
            }

            if ($title === '') {
                $title = Str::limit($source->title.' (Visualizer)', 200, '');
            }
            $topic = $topic !== '' ? $topic : (string) ($source->topic ?? '');
            $languageCode = $source->language_code ?: $languageCode;
            $durationMinutes = $durationMinutes ?? (float) $source->duration_minutes;

            $formattedScript = ArabicTashkeelService::formatMultilingualLines(trim($sourceScript));
            $lyricLines = preg_split('/(?<=[.!?])\s+|\r?\n/', $formattedScript) ?: [];
            $lyricText = implode("\n", array_values(array_filter(array_map('trim', $lyricLines))));

            $renderSettings = [
                'visualizer_audio_asset_uuid' => $audioUuid,
                'visualizer_audio_name' => Str::limit($source->title, 80, '').'.wav',
                'visualizer_audio_duration_ms' => $audioDurationMs,
                'visualizer_state' => [
                    'tt1' => $source->title,
                    'tt2' => 'Studio Produksi',
                    'lyr' => $lyricText,
                    'pb' => 'card',
                    'pbt' => true,
                    'lbg' => 'teks',
                ],
            ];
        }

        if ($type === ProjectType::Podcast) {
            $renderSettings = [
                'podcast_state' => PodcastStudioService::defaultState(
                    ! empty($validated['podcast_style'])
                        ? ['podcast_style' => $validated['podcast_style']]
                        : null
                ),
            ];
        }

        if ($type === ProjectType::Ad) {
            $adCat = ! empty($validated['ad_category']) ? (string) $validated['ad_category'] : 'unboxing';
            $adOverrides = array_filter([
                'brand_name' => $title !== '' ? $title : null,
                'product_brief' => $topic !== '' ? $topic : null,
            ], fn ($v): bool => $v !== null);
            $renderSettings = [
                'ad_state' => AdStudioService::defaultState($adOverrides, $adCat),
            ];
        }

        if ($title === '') {
            $fallbackTitle = match ($type) {
                ProjectType::Motion => 'Proyek Motion Baru',
                ProjectType::Voice => 'Proyek Studio VO Baru',
                ProjectType::Visualizer => 'Visualizer Musik Baru',
                ProjectType::Podcast => 'Podcast AI 2 Karakter Baru',
                ProjectType::Ad => 'Iklan Produk Baru',
                default => 'Proyek Video Baru',
            };
            $title = $topic !== '' ? Str::limit($topic, 80, '') : $fallbackTitle;
        }

        $rawCategory = Str::limit(trim((string) ($validated['category'] ?? '')), 60, '');
        $category = $rawCategory !== '' ? $rawCategory : null;

        $project = Project::query()->create([
            'user_id' => $user->id,
            'type' => $type,
            'title' => $title,
            'category' => $category,
            'niche_id' => $niche?->id,
            'motion_style_id' => $motionStyle?->id,
            'topic' => $topic !== '' ? $topic : null,
            'language_code' => $languageCode,
            'duration_minutes' => (float) ($durationMinutes ?? match ($type) {
                ProjectType::Motion => 1.0,
                ProjectType::Voice, ProjectType::Visualizer, ProjectType::Podcast => 3.0,
                default => 5.0,
            }),
            'visual_style_id' => $defaultStyle?->id,
            'voice_id' => $defaultVoice?->id,
            'aspect_ratio' => $aspectRatio,
            'render_settings' => $renderSettings,
            'status' => ProjectStatus::Draft,
        ]);

        return response()->json([
            'project' => $project->load(['niche', 'motionStyle', 'visualStyle', 'voice']),
        ], 201);
    }

    public function show(Project $project): JsonResponse
    {
        Gate::authorize('view', $project);

        return response()->json([
            'project' => $project->load(['niche', 'motionStyle', 'visualStyle', 'voice', 'motionPlan']),
        ]);
    }

    public function update(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        /** @var array<string, mixed> $validated */
        $validated = $request->validate([
            'title' => ['sometimes', 'string', 'max:200'],
            'category' => ['sometimes', 'nullable', 'string', 'max:60'],
            'topic' => ['sometimes', 'nullable', 'string', 'max:500'],
            'language_code' => ['sometimes', 'string', 'max:8'],
            'duration_minutes' => ['sometimes', 'numeric', 'min:0.5', 'max:30'],
            'aspect_ratio' => ['sometimes', Rule::in(['16:9', '9:16', '1:1', '4:5', '4:3'])],
            'visual_style_id' => ['sometimes', 'nullable', 'integer', 'exists:visual_styles,id'],
            'voice_id' => ['sometimes', 'nullable', 'integer', 'exists:voices,id'],
            'voice_style_note' => ['sometimes', 'nullable', 'string', 'max:200'],
            'seo' => ['sometimes', 'nullable', 'array'],
            'render_settings' => ['sometimes', 'nullable', 'array'],
        ]);

        if (array_key_exists('category', $validated)) {
            $cleanCategory = Str::limit(trim((string) ($validated['category'] ?? '')), 60, '');
            $validated['category'] = $cleanCategory !== '' ? $cleanCategory : null;
        }

        $styleChanged = array_key_exists('visual_style_id', $validated) && (int) $validated['visual_style_id'] !== (int) $project->visual_style_id;
        $secondaryBefore = $project->render_settings['secondary_visual_style_id'] ?? null;

        $project->fill($validated)->save();

        $secondaryAfter = $project->render_settings['secondary_visual_style_id'] ?? null;
        if ($styleChanged || $secondaryBefore !== $secondaryAfter) {
            $sceneIds = $project->scenes()->pluck('id');
            if ($sceneIds->isNotEmpty()) {
                \App\Models\Shot::query()->whereIn('scene_id', $sceneIds)->update(['image_prompt_en' => null]);
            }
        }

        return response()->json(['project' => $project->fresh()]);
    }

    public function destroy(Project $project): JsonResponse
    {
        Gate::authorize('delete', $project);
        $project->delete();

        return response()->json(['message' => 'Proyek dipindahkan ke tempat sampah (30 hari).']);
    }

    public function duplicate(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('view', $project);

        /** @var User $user */
        $user = $request->user();

        $copy = DB::transaction(function () use ($project, $user): Project {
            $clone = $project->replicate(['uuid', 'deleted_at', 'created_at', 'updated_at']);
            $clone->uuid = (string) Str::uuid();
            $clone->user_id = $user->id;
            $clone->title = Str::limit($project->title.' (Salinan)', 200, '');
            $clone->save();

            foreach ($project->scenes()->with('shots')->get() as $scene) {
                $newScene = $scene->replicate(['created_at', 'updated_at']);
                $newScene->project_id = $clone->id;
                $newScene->save();

                foreach ($scene->shots as $shot) {
                    $newShot = $shot->replicate(['created_at', 'updated_at']);
                    $newShot->scene_id = $newScene->id;
                    $newShot->save();
                }
            }

            if ($project->motionPlan !== null) {
                $newPlan = $project->motionPlan->replicate(['created_at', 'updated_at']);
                $newPlan->project_id = $clone->id;
                $newPlan->save();
            }

            return $clone;
        });

        return response()->json(['project' => $copy], 201);
    }

    public function export(Project $project): JsonResponse
    {
        Gate::authorize('view', $project);
        $project->load(['scenes.shots', 'motionPlan']);

        return response()->json([
            'version' => 1,
            'exported_at' => now()->toIso8601String(),
            'project' => [
                'type' => $project->type->value,
                'title' => $project->title,
                'topic' => $project->topic,
                'language_code' => $project->language_code,
                'duration_minutes' => $project->duration_minutes,
                'aspect_ratio' => $project->aspect_ratio,
                'chosen_angle' => $project->chosen_angle,
                'angles' => $project->angles,
                'character_dna' => $project->character_dna,
                'seo' => $project->seo,
                'render_settings' => $project->render_settings,
            ],
            'scenes' => $project->scenes->map(fn (Scene $sc): array => [
                'position' => $sc->position,
                'title' => $sc->title,
                'narration' => $sc->narration,
                'emotion_note' => $sc->emotion_note,
                'shots' => $sc->shots->map(fn (Shot $sh): array => [
                    'position' => $sh->position,
                    'title' => $sh->title,
                    'image_prompt' => $sh->image_prompt,
                    'video_prompt' => $sh->video_prompt,
                    'camera_effect' => $sh->camera_effect,
                    'overlay_effect' => $sh->overlay_effect,
                ])->values()->all(),
            ])->values()->all(),
            'motion_plan' => $project->motionPlan?->plan,
        ]);
    }

    /**
     * Strictly whitelist imported fields and strip all unknown/foreign properties (T-17).
     */
    public function import(Request $request): JsonResponse
    {
        /** @var array{data: array<string, mixed>} $validated */
        $validated = $request->validate([
            'data' => ['required', 'array'],
            'data.project' => ['required', 'array'],
            'data.project.title' => ['required', 'string', 'max:200'],
            'data.project.type' => ['required', Rule::in(['video', 'motion', 'voice', 'visualizer'])],
        ]);

        /** @var User $user */
        $user = $request->user();
        $rawProject = $validated['data']['project'];
        $rawScenes = is_array($validated['data']['scenes'] ?? null) ? $validated['data']['scenes'] : [];
        $rawMotionPlan = is_array($validated['data']['motion_plan'] ?? null) ? $validated['data']['motion_plan'] : null;

        $imported = DB::transaction(function () use ($user, $rawProject, $rawScenes, $rawMotionPlan): Project {
            $type = ProjectType::from((string) $rawProject['type']);

            $project = Project::query()->create([
                'user_id' => $user->id,
                'type' => $type,
                'title' => Str::limit((string) $rawProject['title'], 200, ''),
                'topic' => isset($rawProject['topic']) ? (string) $rawProject['topic'] : null,
                'language_code' => isset($rawProject['language_code']) ? substr((string) $rawProject['language_code'], 0, 8) : 'id',
                'duration_minutes' => max(0.5, min(30.0, (float) ($rawProject['duration_minutes'] ?? 5.0))),
                'aspect_ratio' => in_array($rawProject['aspect_ratio'] ?? '', ['16:9', '9:16', '1:1', '4:5', '4:3'], true)
                    ? (string) $rawProject['aspect_ratio']
                    : '16:9',
                'chosen_angle' => is_array($rawProject['chosen_angle'] ?? null) ? $rawProject['chosen_angle'] : null,
                'angles' => is_array($rawProject['angles'] ?? null) ? $rawProject['angles'] : null,
                'character_dna' => is_array($rawProject['character_dna'] ?? null) ? $rawProject['character_dna'] : null,
                'seo' => is_array($rawProject['seo'] ?? null) ? $rawProject['seo'] : null,
                'render_settings' => is_array($rawProject['render_settings'] ?? null) ? $rawProject['render_settings'] : null,
                'status' => ProjectStatus::Draft,
            ]);

            foreach (array_slice($rawScenes, 0, 42) as $sIdx => $sc) {
                if (! is_array($sc)) {
                    continue;
                }
                $scene = Scene::query()->create([
                    'project_id' => $project->id,
                    'position' => (int) ($sc['position'] ?? ($sIdx + 1)),
                    'title' => Str::limit((string) ($sc['title'] ?? 'Adegan '.($sIdx + 1)), 200, ''),
                    'narration' => (string) ($sc['narration'] ?? ''),
                    'emotion_note' => isset($sc['emotion_note']) ? (string) $sc['emotion_note'] : null,
                ]);

                $shots = is_array($sc['shots'] ?? null) ? array_slice($sc['shots'], 0, 4) : [];
                foreach ($shots as $shIdx => $sh) {
                    if (! is_array($sh)) {
                        continue;
                    }
                    Shot::query()->create([
                        'scene_id' => $scene->id,
                        'position' => (int) ($sh['position'] ?? ($shIdx + 1)),
                        'title' => Str::limit((string) ($sh['title'] ?? 'Shot '.($shIdx + 1)), 200, ''),
                        'image_prompt' => (string) ($sh['image_prompt'] ?? ''),
                        'video_prompt' => isset($sh['video_prompt']) ? (string) $sh['video_prompt'] : null,
                        'camera_effect' => isset($sh['camera_effect']) ? (string) $sh['camera_effect'] : 'zoom_in',
                        'overlay_effect' => isset($sh['overlay_effect']) ? (string) $sh['overlay_effect'] : 'none',
                    ]);
                }
            }

            if ($rawMotionPlan !== null) {
                MotionPlan::query()->create([
                    'project_id' => $project->id,
                    'plan' => $rawMotionPlan,
                    'version' => 1,
                ]);
            }

            return $project;
        });

        return response()->json([
            'message' => 'Proyek berhasil diimpor.',
            'project' => $imported,
        ], 201);
    }
}
