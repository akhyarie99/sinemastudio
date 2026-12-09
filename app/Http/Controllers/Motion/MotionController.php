<?php

declare(strict_types=1);

namespace App\Http\Controllers\Motion;

use App\Enums\AssetKind;
use App\Enums\ProjectType;
use App\Http\Controllers\Controller;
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
}
