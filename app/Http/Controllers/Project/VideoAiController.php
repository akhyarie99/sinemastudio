<?php

declare(strict_types=1);

namespace App\Http\Controllers\Project;

use App\Enums\AssetKind;
use App\Enums\ProjectType;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\Project;
use App\Models\User;
use App\Services\Studio\AssetService;
use App\Services\Studio\CharacterDnaService;
use App\Services\Studio\StudioScriptService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class VideoAiController extends Controller
{
    public function __construct(
        private readonly StudioScriptService $scriptService,
        private readonly CharacterDnaService $characterDnaService,
        private readonly AssetService $assetService,
    ) {
    }

    public function storyboard(Project $project): Response
    {
        Gate::authorize('view', $project);

        if ($project->type !== ProjectType::Video) {
            abort(404);
        }

        $project->load([
            'niche',
            'visualStyle',
            'voice',
            'series:id,uuid,title',
            'scenes.voiceAsset',
            'scenes.shots.imageAsset',
            'scenes.shots.videoAsset',
            'scenes.shots.userAsset',
        ]);

        $scenes = $project->scenes->map(function ($scene): array {
            return [
                'id' => $scene->id,
                'position' => $scene->position,
                'title' => $scene->title,
                'narration' => $scene->narration,
                'emotion_note' => $scene->emotion_note,
                'voice_status' => $scene->voice_status,
                'voice_duration_ms' => $scene->voice_duration_ms,
                'voice_url' => $scene->voiceAsset !== null ? $this->assetService->signedUrl($scene->voiceAsset) : null,
                'last_error' => $scene->last_error,
                'shots' => $scene->shots->map(function ($shot): array {
                    $displayAsset = $shot->userAsset ?? $shot->imageAsset;

                    return [
                        'id' => $shot->id,
                        'position' => $shot->position,
                        'title' => $shot->title,
                        'image_prompt' => $shot->image_prompt,
                        'image_prompt_en' => $shot->image_prompt_en,
                        'video_prompt' => $shot->video_prompt,
                        'image_status' => $shot->image_status,
                        'video_status' => $shot->video_status,
                        'camera_effect' => $shot->camera_effect,
                        'overlay_effect' => $shot->overlay_effect,
                        'image_url' => $displayAsset !== null ? $this->assetService->signedUrl($displayAsset) : null,
                        'video_url' => $shot->videoAsset !== null ? $this->assetService->signedUrl($shot->videoAsset) : null,
                        'last_error' => $shot->last_error,
                    ];
                })->values()->all(),
            ];
        })->values()->all();

        $activeBatch = $project->batches()->latest('id')->first();

        return Inertia::render('Project/Storyboard', [
            'project' => $project,
            'scenes' => $scenes,
            'active_batch' => $activeBatch,
        ]);
    }

    public function generateAngles(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        /** @var array{topic: string, language_code: string} $validated */
        $validated = $request->validate([
            'topic' => ['required', 'string', 'min:3', 'max:300'],
            'language_code' => ['required', 'string', 'max:8'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $job = $this->scriptService->enqueueAngles($user, $project, $validated['topic'], $validated['language_code']);

        return response()->json(['job' => $job], 202);
    }

    public function generateScript(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        /** @var array{angle_index: int, duration_minutes: int|float} $validated */
        $validated = $request->validate([
            'angle_index' => ['required', 'integer', 'min:0', 'max:2'],
            'duration_minutes' => ['required', 'numeric', Rule::in([1, 3, 5, 8, 10, 15, 20, 30])],
        ]);

        /** @var User $user */
        $user = $request->user();
        $job = $this->scriptService->enqueueScript($user, $project, (int) $validated['angle_index'], (float) $validated['duration_minutes']);

        return response()->json(['job' => $job], 202);
    }

    public function saveCharacterDna(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        /** @var array<string, mixed> $validated */
        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:120'],
            'age_gender' => ['nullable', 'string', 'max:120'],
            'face_hair' => ['nullable', 'string', 'max:200'],
            'posture' => ['nullable', 'string', 'max:120'],
            'clothing' => ['nullable', 'string', 'max:200'],
            'details' => ['nullable', 'string', 'max:300'],
            'ref_image' => ['nullable', 'file', 'max:5120'],
        ]);

        /** @var User $user */
        $user = $request->user();

        if ($request->hasFile('ref_image') && $request->file('ref_image') !== null) {
            $asset = $this->assetService->storeUploadedFile($user, $request->file('ref_image'), AssetKind::Ref, $project);
            $project->forceFill(['character_ref_asset_id' => $asset->id])->save();
        }

        unset($validated['ref_image']);
        $updatedShots = $this->characterDnaService->applyToProject($project, $validated);

        return response()->json([
            'message' => 'Kunci Karakter (DNA) berhasil disimpan dan diterapkan.',
            'character_dna' => $project->fresh()?->character_dna,
            'updated_shots' => $updatedShots,
        ]);
    }

    public function flowPacket(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('view', $project);

        if ($project->type !== ProjectType::Video) {
            abort(404);
        }

        $project->load([
            'visualStyle',
            'series:id,title',
            'scenes.shots.imageAsset',
            'scenes.shots.userAsset',
            'scenes.shots.videoAsset',
        ]);

        $dna = is_array($project->character_dna) ? $project->character_dna : [];
        $charLockText = $this->characterDnaService->buildLockBlock($dna);
        if ($charLockText === '' && $project->topic) {
            $charLockText = "Consistent main character and setting for: {$project->topic}";
        }

        $hostRefUrl = null;
        if ($project->character_ref_asset_id !== null) {
            $refAsset = Asset::query()->find($project->character_ref_asset_id);
            if ($refAsset !== null) {
                $hostRefUrl = $this->assetService->signedUrl($refAsset);
            }
        }

        $styleName = $project->visualStyle?->name ?? 'Cinematic Realistic';
        $shots = [];
        $counter = 1;

        foreach ($project->scenes as $scene) {
            $sceneShots = $scene->shots;
            $perShotDur = max(2500, (int) round(($scene->voice_duration_ms ?: 12000) / max(1, $sceneShots->count())));

            foreach ($sceneShots as $shot) {
                $pad = str_pad((string) $counter, 2, '0', STR_PAD_LEFT);
                $imgAsset = $shot->userAsset ?? $shot->imageAsset;
                $camera = (string) ($shot->camera_effect ?? 'zoom_in');
                $basePrompt = trim((string) ($shot->video_prompt ?: ($shot->image_prompt_en ?: $shot->image_prompt)));
                $flowPrompt = trim("{$basePrompt}. Visual style: {$styleName}. Camera motion: {$camera}. Maintain identical character appearance, face, outfit, and lighting.");

                $shots[] = [
                    'index' => $counter,
                    'shot_id' => $shot->id,
                    'scene_id' => $scene->id,
                    'filename' => "shot_{$pad}.mp4",
                    'image_filename' => "shot_{$pad}.png",
                    'speaker' => 'narrator',
                    'speaker_name' => $scene->title,
                    'emotion' => $scene->emotion_note ?: 'cinematic',
                    'camera_angle' => $camera,
                    'duration_ms' => (int) ($shot->duration_ms ?: $perShotDur),
                    'image_url' => $imgAsset !== null ? $this->assetService->signedUrl($imgAsset) : null,
                    'video_url' => $shot->videoAsset !== null ? $this->assetService->signedUrl($shot->videoAsset) : null,
                    'flow_prompt' => $flowPrompt,
                    'text' => (string) $scene->narration,
                ];
                $counter++;
            }
        }

        return response()->json([
            'schema_version' => 1,
            'project_type' => 'video',
            'project_uuid' => $project->uuid,
            'title' => $project->title,
            'series_title' => $project->series?->title,
            'aspect_ratio' => $project->aspect_ratio,
            'studio_origin' => $request->getSchemeAndHttpHost(),
            'character_lock' => [
                'host' => $charLockText,
                'studio' => "{$styleName} — {$project->topic}",
            ],
            'master_images' => [
                'host_ref_url' => $hostRefUrl,
            ],
            'shots' => $shots,
        ]);
    }
}
