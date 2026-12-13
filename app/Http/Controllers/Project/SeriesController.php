<?php

declare(strict_types=1);

namespace App\Http\Controllers\Project;

use App\Enums\GenerationJobType;
use App\Http\Controllers\Controller;
use App\Models\GenerationJob;
use App\Models\Niche;
use App\Models\Project;
use App\Models\User;
use App\Models\VideoSeries;
use App\Services\Series\SeriesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class SeriesController extends Controller
{
    public function __construct(
        private readonly SeriesService $seriesService,
    ) {
    }

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        $seriesList = VideoSeries::query()
            ->where('user_id', $user->id)
            ->with('niche:id,slug,name')
            ->withCount('projects')
            ->orderByDesc('updated_at')
            ->get()
            ->map(function (VideoSeries $series): array {
                $builtCount = $series->projects()->has('scenes')->count();

                return [
                    'uuid' => $series->uuid,
                    'title' => $series->title,
                    'topic' => $series->topic,
                    'episode_count' => $series->episode_count,
                    'duration_per_episode' => $series->duration_per_episode,
                    'aspect_ratio' => $series->aspect_ratio,
                    'language_code' => $series->language_code,
                    'status' => $series->status,
                    'niche' => $series->niche,
                    'projects_count' => $series->projects_count,
                    'built_count' => $builtCount,
                    'updated_at' => $series->updated_at,
                ];
            });

        return Inertia::render('Series/Index', [
            'seriesList' => $seriesList,
        ]);
    }

    public function show(Request $request, VideoSeries $series): Response
    {
        Gate::authorize('view', $series);

        $this->seriesService->ensureEpisodeProjects($series);
        $series->load(['niche:id,slug,name', 'visualStyle:id,slug,name', 'voice:id,slug,display_name,persona']);

        return Inertia::render('Series/Show', [
            'series' => $this->serializeSeries($series),
            'episodes' => $this->serializeEpisodes($series),
        ]);
    }

    public function status(VideoSeries $series): JsonResponse
    {
        Gate::authorize('view', $series);

        $series->load(['niche:id,slug,name', 'visualStyle:id,slug,name', 'voice:id,slug,display_name,persona']);

        return response()->json([
            'series' => $this->serializeSeries($series),
            'episodes' => $this->serializeEpisodes($series),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'project_uuid' => ['nullable', 'string', 'exists:projects,uuid'],
            'niche_slug' => ['nullable', 'string', 'exists:niches,slug'],
            'title' => ['nullable', 'string', 'max:200'],
            'topic' => ['required', 'string', 'min:3', 'max:500'],
            'source_angles' => ['nullable', 'array', 'max:3'],
            'language_code' => ['required', 'string', 'max:12'],
            'aspect_ratio' => ['required', Rule::in(['16:9', '9:16'])],
            'episode_count' => ['required', 'integer', 'min:2', 'max:50'],
            'duration_per_episode' => ['required', 'numeric', 'min:0.5', 'max:30'],
            'visual_style_id' => ['nullable', 'integer', 'exists:visual_styles,id'],
            'voice_id' => ['nullable', 'integer', 'exists:voices,id'],
            'auto_generate_outline' => ['nullable', 'boolean'],
        ]);

        $sourceProject = null;
        if (! empty($validated['project_uuid'])) {
            $sourceProject = Project::query()
                ->where('uuid', $validated['project_uuid'])
                ->where('user_id', $user->id)
                ->first();
        }

        $nicheId = $sourceProject?->niche_id;
        if ($nicheId === null && ! empty($validated['niche_slug'])) {
            $nicheId = Niche::query()->where('slug', $validated['niche_slug'])->value('id');
        }

        $angles = $validated['source_angles'] ?? ($sourceProject?->angles ?? []);
        $title = trim((string) ($validated['title'] ?? ''));
        if ($title === '') {
            $firstAngleTitle = is_array($angles[0] ?? null) ? trim((string) ($angles[0]['title'] ?? '')) : '';
            $title = Str::limit($firstAngleTitle !== '' ? $firstAngleTitle : $validated['topic'], 120, '');
        }

        $series = VideoSeries::query()->create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $user->id,
            'niche_id' => $nicheId,
            'visual_style_id' => $validated['visual_style_id'] ?? $sourceProject?->visual_style_id,
            'voice_id' => $validated['voice_id'] ?? $sourceProject?->voice_id,
            'title' => $title,
            'topic' => trim($validated['topic']),
            'source_angles' => is_array($angles) ? array_values($angles) : [],
            'language_code' => $validated['language_code'],
            'aspect_ratio' => $validated['aspect_ratio'],
            'episode_count' => (int) $validated['episode_count'],
            'duration_per_episode' => (float) $validated['duration_per_episode'],
            'character_dna' => $sourceProject?->character_dna,
            'character_ref_asset_id' => $sourceProject?->character_ref_asset_id,
            'outline' => [],
            'status' => 'draft',
        ]);

        if ((bool) ($validated['auto_generate_outline'] ?? false)) {
            $this->seriesService->generateOutline($user, $series);
        } else {
            $this->seriesService->ensureEpisodeProjects($series);
        }

        $series->load(['niche:id,slug,name', 'visualStyle:id,slug,name', 'voice:id,slug,display_name,persona']);

        return response()->json([
            'series' => $this->serializeSeries($series),
            'episodes' => $this->serializeEpisodes($series),
        ], 201);
    }

    public function generateOutline(Request $request, VideoSeries $series): JsonResponse
    {
        Gate::authorize('update', $series);

        /** @var User $user */
        $user = $request->user();

        $this->seriesService->generateOutline($user, $series);
        $series->load(['niche:id,slug,name', 'visualStyle:id,slug,name', 'voice:id,slug,display_name,persona']);

        return response()->json([
            'series' => $this->serializeSeries($series),
            'episodes' => $this->serializeEpisodes($series),
        ]);
    }

    public function update(Request $request, VideoSeries $series): JsonResponse
    {
        Gate::authorize('update', $series);

        $validated = $request->validate([
            'title' => ['sometimes', 'string', 'min:2', 'max:200'],
            'topic' => ['sometimes', 'string', 'min:3', 'max:500'],
            'aspect_ratio' => ['sometimes', Rule::in(['16:9', '9:16'])],
            'duration_per_episode' => ['sometimes', 'numeric', 'min:0.5', 'max:30'],
            'visual_style_id' => ['nullable', 'integer', 'exists:visual_styles,id'],
            'voice_id' => ['nullable', 'integer', 'exists:voices,id'],
            'outline' => ['sometimes', 'array'],
            'outline.*.part' => ['required_with:outline', 'integer', 'min:1'],
            'outline.*.title' => ['required_with:outline', 'string', 'max:200'],
            'outline.*.summary' => ['nullable', 'string', 'max:1500'],
            'outline.*.hook' => ['nullable', 'string', 'max:500'],
            'outline.*.cliffhanger' => ['nullable', 'string', 'max:500'],
        ]);

        if (isset($validated['outline'])) {
            usort($validated['outline'], static fn (array $a, array $b): int => (int) $a['part'] <=> (int) $b['part']);
        }

        $series->forceFill($validated)->save();
        $this->seriesService->ensureEpisodeProjects($series);
        $series->load(['niche:id,slug,name', 'visualStyle:id,slug,name', 'voice:id,slug,display_name,persona']);

        return response()->json([
            'series' => $this->serializeSeries($series),
            'episodes' => $this->serializeEpisodes($series),
        ]);
    }

    public function saveCharacterDna(Request $request, VideoSeries $series): JsonResponse
    {
        Gate::authorize('update', $series);

        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:80'],
            'age_gender' => ['nullable', 'string', 'max:80'],
            'face_hair' => ['nullable', 'string', 'max:255'],
            'posture' => ['nullable', 'string', 'max:120'],
            'clothing' => ['nullable', 'string', 'max:255'],
            'details' => ['nullable', 'string', 'max:255'],
        ]);

        $updatedShots = $this->seriesService->applyCharacterDna($series, $validated);

        return response()->json([
            'character_dna' => $validated,
            'updated_shots' => $updatedShots,
        ]);
    }

    public function appendParts(Request $request, VideoSeries $series): JsonResponse
    {
        Gate::authorize('update', $series);

        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'additional_count' => ['required', 'integer', 'min:1', 'max:20'],
        ]);

        $this->seriesService->appendParts($user, $series, (int) $validated['additional_count']);
        $series->load(['niche:id,slug,name', 'visualStyle:id,slug,name', 'voice:id,slug,display_name,persona']);

        return response()->json([
            'series' => $this->serializeSeries($series),
            'episodes' => $this->serializeEpisodes($series),
        ]);
    }

    public function buildEpisodes(Request $request, VideoSeries $series): JsonResponse
    {
        Gate::authorize('update', $series);

        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'part_numbers' => ['nullable', 'array'],
            'part_numbers.*' => ['integer', 'min:1', 'max:50'],
        ]);

        $partNumbers = isset($validated['part_numbers'])
            ? array_values(array_map('intval', $validated['part_numbers']))
            : null;

        $jobs = $this->seriesService->enqueueEpisodeScripts($user, $series, $partNumbers);

        return response()->json([
            'queued_count' => count($jobs),
            'jobs' => array_map(static fn (GenerationJob $job): array => [
                'uuid' => $job->uuid,
                'project_id' => $job->project_id,
                'series_part_number' => $job->payload['series_part_number'] ?? null,
                'status' => $job->status->value,
            ], $jobs),
        ]);
    }

    public function destroy(VideoSeries $series): JsonResponse
    {
        Gate::authorize('delete', $series);

        $series->delete();

        return response()->json(['deleted' => true]);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeSeries(VideoSeries $series): array
    {
        return [
            'uuid' => $series->uuid,
            'title' => $series->title,
            'topic' => $series->topic,
            'source_angles' => $series->source_angles ?? [],
            'language_code' => $series->language_code,
            'aspect_ratio' => $series->aspect_ratio,
            'episode_count' => $series->episode_count,
            'duration_per_episode' => $series->duration_per_episode,
            'visual_style_id' => $series->visual_style_id,
            'voice_id' => $series->voice_id,
            'character_dna' => $series->character_dna ?? [
                'name' => '',
                'age_gender' => '',
                'face_hair' => '',
                'posture' => '',
                'clothing' => '',
                'details' => '',
            ],
            'outline' => $series->outline ?? [],
            'status' => $series->status,
            'niche' => $series->niche,
            'visual_style' => $series->visualStyle,
            'voice' => $series->voice,
            'updated_at' => $series->updated_at,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function serializeEpisodes(VideoSeries $series): array
    {
        $projects = $series->projects()
            ->withCount('scenes')
            ->orderBy('series_part_number')
            ->get();

        $projectIds = $projects->pluck('id')->all();
        $latestJobs = $projectIds === []
            ? collect()
            : GenerationJob::query()
                ->whereIn('project_id', $projectIds)
                ->where('type', GenerationJobType::Script)
                ->orderByDesc('id')
                ->get()
                ->unique('project_id')
                ->keyBy('project_id');

        $outlineByPart = [];
        foreach (is_array($series->outline) ? $series->outline : [] as $item) {
            if (is_array($item) && isset($item['part'])) {
                $outlineByPart[(int) $item['part']] = $item;
            }
        }

        return $projects->map(function (Project $p) use ($latestJobs, $outlineByPart): array {
            $part = (int) $p->series_part_number;
            $outlineItem = $outlineByPart[$part] ?? [];
            /** @var GenerationJob|null $job */
            $job = $latestJobs->get($p->id);

            return [
                'part' => $part,
                'project_uuid' => $p->uuid,
                'title' => $p->title,
                'duration_minutes' => $p->duration_minutes,
                'aspect_ratio' => $p->aspect_ratio,
                'scenes_count' => $p->scenes_count,
                'progress_pct' => $p->progress_pct,
                'summary' => (string) ($outlineItem['summary'] ?? ($p->chosen_angle['perspective'] ?? '')),
                'hook' => (string) ($outlineItem['hook'] ?? ($p->chosen_angle['hook'] ?? '')),
                'cliffhanger' => (string) ($outlineItem['cliffhanger'] ?? ($p->chosen_angle['series_context']['cliffhanger'] ?? '')),
                'script_job' => $job !== null ? [
                    'uuid' => $job->uuid,
                    'status' => $job->status->value,
                    'error_message' => $job->error_message,
                ] : null,
            ];
        })->values()->all();
    }
}
