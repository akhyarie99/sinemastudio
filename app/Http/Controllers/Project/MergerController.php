<?php

declare(strict_types=1);

namespace App\Http\Controllers\Project;

use App\Enums\AssetKind;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\Project;
use App\Models\Scene;
use App\Models\Shot;
use App\Models\User;
use App\Services\Render\RenderQuotaService;
use App\Services\Studio\AssetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

final class MergerController extends Controller
{
    public function __construct(
        private readonly AssetService $assetService,
        private readonly RenderQuotaService $renderQuotaService,
    ) {
    }

    public function show(Request $request, Project $project): Response
    {
        Gate::authorize('view', $project);

        $project->load([
            'niche',
            'scenes.voiceAsset',
            'scenes.shots.imageAsset',
            'scenes.shots.videoAsset',
            'scenes.shots.userAsset',
        ]);

        /** @var User $user */
        $user = $request->user();

        $scenes = $project->scenes->map(function ($scene): array {
            return [
                'id' => $scene->id,
                'position' => $scene->position,
                'title' => $scene->title,
                'narration' => $scene->narration,
                'voice_status' => $scene->voice_status,
                'voice_duration_ms' => $scene->voice_duration_ms,
                'voice_url' => $scene->voiceAsset !== null ? $this->assetService->signedUrl($scene->voiceAsset) : null,
                'shots' => $scene->shots->map(function ($shot): array {
                    $imgAsset = $shot->userAsset ?? $shot->imageAsset;

                    return [
                        'id' => $shot->id,
                        'position' => $shot->position,
                        'title' => $shot->title,
                        'image_status' => $shot->image_status,
                        'video_status' => $shot->video_status,
                        'camera_effect' => $shot->camera_effect,
                        'overlay_effect' => $shot->overlay_effect,
                        'duration_ms' => $shot->duration_ms,
                        'image_url' => $imgAsset !== null ? $this->assetService->signedUrl($imgAsset) : null,
                        'video_url' => $shot->videoAsset !== null ? $this->assetService->signedUrl($shot->videoAsset) : null,
                    ];
                })->values()->all(),
            ];
        })->values()->all();

        $settings = $project->render_settings ?? [];
        $bgmAsset = ! empty($settings['bgm_asset_uuid'])
            ? Asset::query()->where('uuid', $settings['bgm_asset_uuid'])->where('user_id', $user->id)->first()
            : null;
        $logoAsset = ! empty($settings['watermark_asset_uuid'])
            ? Asset::query()->where('uuid', $settings['watermark_asset_uuid'])->where('user_id', $user->id)->first()
            : null;

        return Inertia::render('Project/Merger', [
            'project' => $project,
            'scenes' => $scenes,
            'free_renders_left' => $this->renderQuotaService->remainingFreeToday($user),
            'has_guarantee' => $this->renderQuotaService->hasProjectGuarantee($project),
            'custom_bgm_url' => $bgmAsset !== null ? $this->assetService->signedUrl($bgmAsset) : null,
            'watermark_logo_url' => $logoAsset !== null ? $this->assetService->signedUrl($logoAsset) : null,
        ]);
    }

    public function uploadBgm(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        /** @var array{audio: \Illuminate\Http\UploadedFile} $validated */
        $validated = $request->validate([
            'audio' => ['required', 'file', 'max:20480'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $asset = $this->assetService->storeUploadedFile($user, $validated['audio'], AssetKind::Bgm, $project);

        $project->forceFill([
            'render_settings' => array_merge($project->render_settings ?? [], [
                'bgm_asset_uuid' => $asset->uuid,
                'bgm_mode' => 'upload',
            ]),
        ])->save();

        return response()->json([
            'asset_uuid' => $asset->uuid,
            'url' => $this->assetService->signedUrl($asset),
        ], 201);
    }

    public function uploadWatermarkLogo(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        /** @var array{logo: \Illuminate\Http\UploadedFile} $validated */
        $validated = $request->validate([
            'logo' => ['required', 'file', 'max:5120'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $asset = $this->assetService->storeUploadedFile($user, $validated['logo'], AssetKind::Logo, $project);

        $project->forceFill([
            'render_settings' => array_merge($project->render_settings ?? [], [
                'watermark_asset_uuid' => $asset->uuid,
                'watermark_type' => 'logo',
            ]),
        ])->save();

        return response()->json([
            'asset_uuid' => $asset->uuid,
            'url' => $this->assetService->signedUrl($asset),
        ], 201);
    }

    public function uploadSceneVoice(Request $request, Scene $scene): JsonResponse
    {
        Gate::authorize('update', $scene);

        /** @var array{audio: \Illuminate\Http\UploadedFile, duration_ms: int} $validated */
        $validated = $request->validate([
            'audio' => ['required', 'file', 'max:20480'],
            'duration_ms' => ['required', 'integer', 'min:1000', 'max:600000'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $asset = $this->assetService->storeUploadedFile(
            $user,
            $validated['audio'],
            AssetKind::Audio,
            $scene->project,
            (int) $validated['duration_ms'],
        );

        $scene->forceFill([
            'voice_asset_id' => $asset->id,
            'voice_duration_ms' => (int) $validated['duration_ms'],
            'voice_status' => 'ready',
            'last_error' => null,
        ])->save();

        return response()->json([
            'asset_uuid' => $asset->uuid,
            'url' => $this->assetService->signedUrl($asset),
            'duration_ms' => (int) $validated['duration_ms'],
        ], 201);
    }

    public function applyCameraAll(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        /** @var array{camera_effect: string} $validated */
        $validated = $request->validate([
            'camera_effect' => ['required', 'string', 'max:40'],
        ]);

        $sceneIds = $project->scenes()->orderBy('position')->pluck('id');

        if ($validated['camera_effect'] === 'random') {
            $pool = \App\Models\CameraEffect::query()
                ->where('slug', '!=', 'static')
                ->pluck('slug')
                ->all();
            if ($pool === []) {
                $pool = ['zoom_in', 'zoom_out', 'pan_left', 'pan_right', 'tilt_up', 'tilt_up_fast', 'tilt_down'];
            }

            $shots = Shot::query()
                ->whereIn('scene_id', $sceneIds)
                ->orderBy('scene_id')
                ->orderBy('position')
                ->get();

            $shotEffects = [];
            $prevEffect = null;
            foreach ($shots as $shot) {
                $candidates = count($pool) > 1
                    ? array_values(array_filter($pool, fn (string $e): bool => $e !== $prevEffect))
                    : $pool;
                $picked = $candidates[array_rand($candidates)];
                $shot->forceFill(['camera_effect' => $picked])->save();
                $shotEffects[$shot->id] = $picked;
                $prevEffect = $picked;
            }

            return response()->json([
                'message' => 'Efek kamera acak bervariasi diterapkan ke semua klip.',
                'shot_effects' => $shotEffects,
            ]);
        }

        Shot::query()->whereIn('scene_id', $sceneIds)->update([
            'camera_effect' => $validated['camera_effect'],
        ]);

        return response()->json(['message' => 'Efek kamera diterapkan ke semua klip.']);
    }
}
