<?php

declare(strict_types=1);

namespace App\Http\Controllers\Motion;

use App\Enums\AssetKind;
use App\Enums\ProjectType;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\MotionPlan;
use App\Models\Project;
use App\Models\User;
use App\Models\Voice;
use App\Services\Motion\MotionService;
use App\Services\Render\RenderQuotaService;
use App\Services\Studio\AssetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class MotionController extends Controller
{
    public function __construct(
        private readonly MotionService $motionService,
        private readonly AssetService $assetService,
        private readonly RenderQuotaService $renderQuotaService,
    ) {
    }

    public function show(Request $request, Project $project): Response
    {
        Gate::authorize('view', $project);

        if ($project->type !== ProjectType::Motion) {
            abort(404);
        }

        $project->load(['motionStyle', 'voice', 'motionPlan.audioAsset']);
        /** @var User $user */
        $user = $request->user();

        $audioUrl = $project->motionPlan?->audioAsset
            ? $this->assetService->signedUrl($project->motionPlan->audioAsset)
            : null;

        if ($project->motionPlan !== null && is_array($project->motionPlan->plan)) {
            $project->motionPlan->plan = $this->hydrateMotionPlanMedia($project->motionPlan->plan, $user);
        }

        return Inertia::render('Motion/Studio', [
            'project' => $project,
            'audio_url' => $audioUrl,
            'free_renders_left' => $this->renderQuotaService->remainingFreeToday($user),
        ]);
    }

    public function generateScript(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        /** @var array{idea: string, duration_minutes: float, language_code?: string|null} $validated */
        $validated = $request->validate([
            'idea' => ['required', 'string', 'min:3', 'max:500'],
            'duration_minutes' => ['required', 'numeric', 'min:0.5', 'max:3'],
            'language_code' => ['nullable', 'string', 'max:8'],
        ]);

        if (! empty($validated['language_code'])) {
            $project->forceFill(['language_code' => $validated['language_code']])->save();
        }

        /** @var User $user */
        $user = $request->user();
        $job = $this->motionService->enqueueScript($user, $project, $validated['idea'], (float) $validated['duration_minutes']);

        return response()->json(['job' => $job], 202);
    }

    public function generateVoice(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        /** @var array{script_text: string, voice_id: int, style_note?: string|null} $validated */
        $validated = $request->validate([
            'script_text' => ['required', 'string', 'min:5', 'max:5000'],
            'voice_id' => ['required', 'integer', 'exists:voices,id'],
            'style_note' => ['nullable', 'string', 'max:200'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $voice = Voice::query()->findOrFail((int) $validated['voice_id']);

        $job = $this->motionService->enqueueVoice(
            $user,
            $project,
            $validated['script_text'],
            $voice,
            $validated['style_note'] ?? null,
        );

        return response()->json(['job' => $job], 202);
    }

    public function uploadAudio(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        /** @var array{audio: \Illuminate\Http\UploadedFile, duration_ms: int, script_text?: string|null} $validated */
        $validated = $request->validate([
            'audio' => ['required', 'file', 'max:20480'],
            'duration_ms' => ['required', 'integer', 'min:1000', 'max:600000'],
            'script_text' => ['nullable', 'string', 'max:5000'],
        ]);

        /** @var User $user */
        $user = $request->user();

        $asset = $this->assetService->storeUploadedFile(
            user: $user,
            file: $validated['audio'],
            kind: AssetKind::Audio,
            project: $project,
            durationMs: (int) $validated['duration_ms'],
        );

        $existingPlan = MotionPlan::query()->where('project_id', $project->id)->first();
        $planData = $existingPlan !== null ? $existingPlan->plan : [
            'version' => 1,
            'style' => $project->motionStyle !== null ? $project->motionStyle->renderer : 'stickman',
            'orientation' => $project->aspect_ratio,
            'fps' => 30,
            'palette' => ['bg' => '#FFF1D6', 'accent' => '#F59E0B', 'ink' => '#1B1B1B'],
            'scenes' => [],
        ];

        if (! empty($planData['scenes']) && is_array($planData['scenes'])) {
            $planData['scenes'] = $this->motionService->alignPlanScenesToAudio(
                $planData['scenes'],
                (int) $validated['duration_ms'],
            );
        }

        MotionPlan::query()->updateOrCreate(
            ['project_id' => $project->id],
            [
                'plan' => $planData,
                'audio_asset_id' => $asset->id,
                'audio_duration_ms' => (int) $validated['duration_ms'],
            ],
        );

        if (! empty($validated['script_text'])) {
            $project->forceFill([
                'render_settings' => array_merge($project->render_settings ?? [], [
                    'motion_script' => $validated['script_text'],
                ]),
            ])->save();
        }

        return response()->json([
            'asset_uuid' => $asset->uuid,
            'audio_url' => $this->assetService->signedUrl($asset),
            'duration_ms' => (int) $validated['duration_ms'],
            'plan' => ! empty($planData['scenes']) ? $planData : null,
        ], 201);
    }

    public function generatePlan(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        /** @var array{script_text: string, orientation: string, show_subtitle: bool, director_note?: string|null} $validated */
        $validated = $request->validate([
            'script_text' => ['required', 'string', 'min:5', 'max:5000'],
            'orientation' => ['required', Rule::in(['9:16', '16:9'])],
            'show_subtitle' => ['required', 'boolean'],
            'director_note' => ['nullable', 'string', 'max:500'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $job = $this->motionService->enqueuePlan(
            $user,
            $project,
            $validated['script_text'],
            $validated['orientation'],
            (bool) $validated['show_subtitle'],
            $validated['director_note'] ?? null,
        );

        return response()->json(['job' => $job], 202);
    }

    public function updatePlan(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        /** @var array{plan: array<string, mixed>} $validated */
        $validated = $request->validate([
            'plan' => ['required', 'array'],
        ]);

        $motionPlan = $this->motionService->saveManualPlan($project, $validated['plan']);

        return response()->json([
            'message' => 'Rencana adegan Motion berhasil disimpan.',
            'motion_plan' => $motionPlan,
        ]);
    }

    public function uploadSceneVideo(Request $request, Project $project, int $index): JsonResponse
    {
        Gate::authorize('update', $project);

        if ($project->type !== ProjectType::Motion) {
            abort(404);
        }

        /** @var array{file: \Illuminate\Http\UploadedFile} $validated */
        $validated = $request->validate([
            'file' => ['required', 'file', 'max:102400'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $motionPlan = $project->motionPlan;
        if ($motionPlan === null || ! is_array($motionPlan->plan) || ! isset($motionPlan->plan['scenes'][$index])) {
            abort(404, 'Adegan Motion tidak ditemukan.');
        }

        $asset = $this->assetService->storeUploadedFile(
            user: $user,
            file: $validated['file'],
            kind: AssetKind::Video,
            project: $project,
        );

        $plan = $motionPlan->plan;
        $plan['scenes'][$index]['video_asset_uuid'] = $asset->uuid;
        $motionPlan->forceFill(['plan' => $plan])->save();

        return response()->json([
            'asset_uuid' => $asset->uuid,
            'video_url' => $this->assetService->signedUrl($asset),
        ], 201);
    }

    public function flowPacket(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('view', $project);

        if ($project->type !== ProjectType::Motion) {
            abort(404);
        }

        /** @var User $user */
        $user = $request->user();
        $project->load(['motionStyle', 'motionPlan']);

        $styleName = $project->motionStyle?->name ?? '2D Motion Animation';
        $styleTagline = $project->motionStyle?->tagline ?? '';
        $plan = is_array($project->motionPlan?->plan) ? $this->hydrateMotionPlanMedia($project->motionPlan->plan, $user) : [];
        $scenes = is_array($plan['scenes'] ?? null) ? $plan['scenes'] : [];

        $shots = [];
        foreach ($scenes as $idx => $scene) {
            if (! is_array($scene)) {
                continue;
            }
            $num = $idx + 1;
            $pad = str_pad((string) $num, 2, '0', STR_PAD_LEFT);
            $rawCamera = $scene['camera'] ?? ($scene['camera_effect'] ?? 'dynamic');
            $camera = is_array($rawCamera)
                ? (string) ($rawCamera['move'] ?? 'dynamic')
                : (string) $rawCamera;

            $rawBackdrop = $scene['backdrop'] ?? ($scene['setting'] ?? ($scene['background'] ?? ''));
            $backdrop = is_array($rawBackdrop)
                ? trim((string) ($rawBackdrop['preset'] ?? ''))
                : trim((string) $rawBackdrop);
            $narration = trim((string) ($scene['narration'] ?? $scene['subtitle'] ?? ''));

            $actorSummary = '';
            if (is_array($scene['actors'] ?? null)) {
                $actorParts = [];
                foreach ($scene['actors'] as $actor) {
                    if (! is_array($actor)) {
                        continue;
                    }
                    $label = trim((string) ($actor['label'] ?? $actor['type'] ?? $actor['variant'] ?? 'character'));
                    $action = trim((string) ($actor['action'] ?? ''));
                    $actorParts[] = $action !== '' ? "{$label} ({$action})" : $label;
                }
                $actorSummary = implode(', ', $actorParts);
            }

            $flowPrompt = trim(
                "Style: {$styleName} ({$styleTagline}). "
                .($backdrop !== '' ? "Setting: {$backdrop}. " : '')
                .($actorSummary !== '' ? "Action: {$actorSummary}. " : '')
                .($narration !== '' ? "Scene context: \"{$narration}\". " : '')
                ."Camera: {$camera}. Maintain consistent characters, outfit, and visual art style across shots."
            );

            $shots[] = [
                'index' => $num,
                'filename' => "motion_{$pad}.mp4",
                'image_filename' => "motion_{$pad}.png",
                'speaker' => 'narrator',
                'speaker_name' => $styleName,
                'emotion' => (string) ($scene['mood'] ?? 'expressive'),
                'camera_angle' => $camera,
                'duration_ms' => max(1500, (int) ($scene['duration_ms'] ?? 4000)),
                'start_ms' => (int) ($scene['start_ms'] ?? 0),
                'end_ms' => (int) ($scene['end_ms'] ?? 4000),
                'image_url' => null,
                'video_url' => $scene['video_url'] ?? null,
                'flow_prompt' => $flowPrompt,
                'text' => $narration,
            ];
        }

        return response()->json([
            'schema_version' => 1,
            'project_type' => 'motion',
            'project_uuid' => $project->uuid,
            'title' => $project->title,
            'aspect_ratio' => $project->aspect_ratio,
            'studio_origin' => $request->getSchemeAndHttpHost(),
            'character_lock' => [
                'host' => "Consistent {$styleName} visual style & characters for: {$project->title}",
                'studio' => "{$styleName} — {$styleTagline}",
            ],
            'master_images' => [],
            'shots' => $shots,
        ]);
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    private function hydrateMotionPlanMedia(array $plan, User $user): array
    {
        if (! isset($plan['scenes']) || ! is_array($plan['scenes'])) {
            return $plan;
        }

        $uuids = [];
        foreach ($plan['scenes'] as $sc) {
            if (is_array($sc) && ! empty($sc['video_asset_uuid'])) {
                $uuids[] = (string) $sc['video_asset_uuid'];
            }
        }

        $assetMap = $uuids !== []
            ? Asset::query()
                ->whereIn('uuid', array_values(array_unique($uuids)))
                ->where('user_id', $user->id)
                ->get()
                ->keyBy('uuid')
            : collect();

        foreach ($plan['scenes'] as $idx => $sc) {
            if (! is_array($sc)) {
                continue;
            }
            $uuid = isset($sc['video_asset_uuid']) ? (string) $sc['video_asset_uuid'] : '';
            $asset = $uuid !== '' ? $assetMap->get($uuid) : null;
            $plan['scenes'][$idx]['video_url'] = $asset instanceof Asset ? $this->assetService->signedUrl($asset) : null;
        }

        return $plan;
    }
}
