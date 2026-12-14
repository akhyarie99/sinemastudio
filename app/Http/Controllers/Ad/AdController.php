<?php

declare(strict_types=1);

namespace App\Http\Controllers\Ad;

use App\Enums\ApiKeyProvider;
use App\Enums\AssetKind;
use App\Enums\AssetSource;
use App\Enums\ProjectType;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\Project;
use App\Models\User;
use App\Models\UserApiKey;
use App\Providers\Ai\Contracts\ImageProvider;
use App\Services\Ad\AdStudioService;
use App\Services\Keys\KeyPool;
use App\Services\Render\RenderQuotaService;
use App\Services\Studio\AssetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class AdController extends Controller
{
    public function __construct(
        private readonly AdStudioService $adService,
        private readonly AssetService $assetService,
        private readonly RenderQuotaService $renderQuotaService,
    ) {
    }

    public function show(Request $request, Project $project): Response
    {
        Gate::authorize('view', $project);

        if ($project->type !== ProjectType::Ad) {
            abort(404);
        }

        /** @var User $user */
        $user = $request->user();
        $raw = is_array($project->render_settings['ad_state'] ?? null)
            ? $project->render_settings['ad_state']
            : [];

        $state = AdStudioService::defaultState($raw);

        return Inertia::render('Ad/Studio', [
            'project' => $project,
            'ad_state' => $this->hydrateUrls($state, $user),
            'presets' => array_map(fn (array $p): array => [
                'category' => $p['category'],
                'brand_name' => $p['brand_name'],
                'tagline' => $p['tagline'],
                'stage_bg' => $p['stage_bg'],
                'accent_color' => $p['accent_color'],
                'duration_sec' => $p['duration_sec'],
                'bpm' => $p['bpm'],
                'beats_count' => count($p['beats']),
            ], AdStudioService::presets()),
            'free_renders_left' => $this->renderQuotaService->remainingFreeToday($user),
        ]);
    }

    public function saveState(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        if ($project->type !== ProjectType::Ad) {
            abort(404);
        }

        /** @var array{title?: string|null, aspect_ratio?: string|null, state: array<string, mixed>} $validated */
        $validated = $request->validate([
            'title' => ['nullable', 'string', 'max:200'],
            'aspect_ratio' => ['nullable', Rule::in(['16:9', '9:16'])],
            'state' => ['required', 'array'],
        ]);

        $incoming = $validated['state'];
        unset($incoming['logo_url']);
        if (isset($incoming['beats']) && is_array($incoming['beats'])) {
            $incoming['beats'] = array_map(function ($b) {
                if (! is_array($b)) {
                    return $b;
                }
                unset($b['media_url'], $b['secondary_media_urls']);

                return $b;
            }, $incoming['beats']);
        }

        $nextState = AdStudioService::defaultState($incoming);
        $nextTitle = trim((string) ($validated['title'] ?? '')) ?: $project->title;

        $project->forceFill([
            'title' => $nextTitle,
            'aspect_ratio' => $validated['aspect_ratio'] ?? $project->aspect_ratio,
            'render_settings' => array_merge($project->render_settings ?? [], [
                'ad_state' => $nextState,
            ]),
        ])->save();

        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'message' => 'Pengaturan Studio Iklan tersimpan.',
            'title' => $nextTitle,
            'ad_state' => $this->hydrateUrls($nextState, $user),
        ]);
    }

    public function applyPreset(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        if ($project->type !== ProjectType::Ad) {
            abort(404);
        }

        /** @var array{category: string} $validated */
        $validated = $request->validate([
            'category' => ['required', Rule::in(AdStudioService::CATEGORIES)],
        ]);

        /** @var User $user */
        $user = $request->user();
        $nextState = AdStudioService::defaultState([], $validated['category']);

        $project->forceFill([
            'render_settings' => array_merge($project->render_settings ?? [], [
                'ad_state' => $nextState,
            ]),
        ])->save();

        return response()->json([
            'ad_state' => $this->hydrateUrls($nextState, $user),
            'message' => 'Template preset iklan berhasil dimuat.',
        ]);
    }

    public function uploadMedia(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        if ($project->type !== ProjectType::Ad) {
            abort(404);
        }

        $validated = $request->validate([
            'role' => ['required', 'in:logo,beat_media,beat_secondary'],
            'beat_index' => ['nullable', 'integer', 'min:0', 'max:30'],
            'file' => ['required', 'file', 'max:102400'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $file = $request->file('file');
        $mime = (string) ($file->getMimeType() ?: $file->getClientMimeType());
        $isVideo = str_starts_with($mime, 'video/');

        $kind = match ($validated['role']) {
            'logo' => AssetKind::Logo,
            default => $isVideo ? AssetKind::Video : AssetKind::Image,
        };

        if ($kind === AssetKind::Video && (int) ($file->getSize() ?: 0) > 15 * 1024 * 1024) {
            $ext = strtolower($file->getClientOriginalExtension() ?: 'mp4');
            $asset = $this->assetService->storeLocalFile(
                user: $user,
                localFilePath: $file->getRealPath(),
                kind: AssetKind::Video,
                source: AssetSource::Upload,
                mime: $mime ?: 'video/mp4',
                extension: $ext,
                project: $project,
                meta: ['original_name' => $file->getClientOriginalName()],
            );
        } else {
            $asset = $this->assetService->storeUploadedFile($user, $file, $kind, $project);
        }

        $raw = is_array($project->render_settings['ad_state'] ?? null) ? $project->render_settings['ad_state'] : [];
        $state = AdStudioService::defaultState($raw);
        $idx = (int) ($validated['beat_index'] ?? 0);

        if ($validated['role'] === 'logo') {
            $state['logo_asset_uuid'] = $asset->uuid;
        } elseif ($validated['role'] === 'beat_media' && isset($state['beats'][$idx])) {
            $state['beats'][$idx]['media_asset_uuid'] = $asset->uuid;
            $state['beats'][$idx]['media_is_video'] = $isVideo;
        } elseif ($validated['role'] === 'beat_secondary' && isset($state['beats'][$idx])) {
            $sec = is_array($state['beats'][$idx]['secondary_media_uuids'] ?? null)
                ? $state['beats'][$idx]['secondary_media_uuids']
                : [];
            $sec[] = $asset->uuid;
            $state['beats'][$idx]['secondary_media_uuids'] = array_slice(array_values(array_unique($sec)), 0, 4);
        }

        $project->forceFill([
            'render_settings' => array_merge($project->render_settings ?? [], ['ad_state' => $state]),
        ])->save();

        return response()->json([
            'asset_uuid' => $asset->uuid,
            'is_video' => $isVideo,
            'url' => $this->assetService->signedUrl($asset),
            'ad_state' => $this->hydrateUrls($state, $user),
        ], 201);
    }

    public function generateBeatSheet(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        if ($project->type !== ProjectType::Ad) {
            abort(404);
        }

        $validated = $request->validate([
            'category' => ['required', Rule::in(AdStudioService::CATEGORIES)],
            'brand_name' => ['required', 'string', 'min:1', 'max:80'],
            'tagline' => ['nullable', 'string', 'max:120'],
            'cta_text' => ['nullable', 'string', 'max:80'],
            'product_brief' => ['required', 'string', 'min:5', 'max:1200'],
            'duration_sec' => ['required', 'integer', 'min:10', 'max:45'],
            'language_code' => ['nullable', 'in:id,en'],
            'attached_media_note' => ['nullable', 'string', 'max:500'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $generated = $this->adService->generateBeatSheetWithGemini($user, $validated);

        $raw = is_array($project->render_settings['ad_state'] ?? null) ? $project->render_settings['ad_state'] : [];
        // Preserve already-uploaded logo or beat media slots by index if beats align
        $oldBeats = is_array($raw['beats'] ?? null) ? $raw['beats'] : [];
        foreach ($generated['beats'] as $i => $b) {
            if (! empty($oldBeats[$i]['media_asset_uuid'])) {
                $generated['beats'][$i]['media_asset_uuid'] = $oldBeats[$i]['media_asset_uuid'];
                $generated['beats'][$i]['media_is_video'] = (bool) ($oldBeats[$i]['media_is_video'] ?? false);
            }
            if (! empty($oldBeats[$i]['secondary_media_uuids'])) {
                $generated['beats'][$i]['secondary_media_uuids'] = $oldBeats[$i]['secondary_media_uuids'];
            }
        }

        $nextState = AdStudioService::defaultState(array_merge($raw, $generated, [
            'category' => $validated['category'],
            'product_brief' => $validated['product_brief'],
            'duration_sec' => (int) $validated['duration_sec'],
        ]));

        $project->forceFill([
            'title' => $nextState['brand_name'].' — Iklan '.ucfirst($validated['category']),
            'topic' => $validated['product_brief'],
            'language_code' => $validated['language_code'] ?? $project->language_code,
            'render_settings' => array_merge($project->render_settings ?? [], ['ad_state' => $nextState]),
        ])->save();

        return response()->json([
            'ad_state' => $this->hydrateUrls($nextState, $user),
            'message' => 'Beat Sheet iklan per-detik berhasil disusun oleh AI!',
        ]);
    }

    public function generateBeatImage(
        Request $request,
        Project $project,
        int $index,
        KeyPool $keyPool,
        ImageProvider $imageProvider,
    ): JsonResponse {
        Gate::authorize('update', $project);

        if ($project->type !== ProjectType::Ad) {
            abort(404);
        }

        /** @var User $user */
        $user = $request->user();
        $state = AdStudioService::defaultState(
            is_array($project->render_settings['ad_state'] ?? null) ? $project->render_settings['ad_state'] : []
        );

        if (! isset($state['beats'][$index]) || ! is_array($state['beats'][$index])) {
            abort(404, 'Adegan beat tidak ditemukan.');
        }

        $beat = $state['beats'][$index];
        $prompt = trim((string) ($request->input('prompt') ?? $beat['image_prompt'] ?? ''));
        if ($prompt === '') {
            $prompt = sprintf(
                'Commercial studio product photography for %s (%s), %s, dramatic lighting, clean sharp focus, 8k advertising aesthetic',
                (string) ($state['brand_name'] ?? 'Brand'),
                (string) ($state['category'] ?? 'product'),
                (string) ($beat['callout_title'] ?? 'hero product shot'),
            );
        }

        $aspect = $project->aspect_ratio === '9:16' ? '9:16' : '16:9';

        $imageResult = $keyPool->runWithRotation(
            $user,
            ApiKeyProvider::Cloudflare,
            fn (UserApiKey $key) => $imageProvider->generate($prompt, $aspect, null, $key),
        );

        $asset = $this->assetService->storeBytes(
            user: $user,
            bytes: $imageResult->bytes,
            kind: AssetKind::Image,
            source: AssetSource::Cloudflare,
            mime: $imageResult->mime,
            extension: $imageResult->extension,
            project: $project,
            width: $imageResult->width,
            height: $imageResult->height,
        );

        $state['beats'][$index]['media_asset_uuid'] = $asset->uuid;
        $state['beats'][$index]['media_is_video'] = false;
        $state['beats'][$index]['image_prompt'] = $prompt;

        $project->forceFill([
            'render_settings' => array_merge($project->render_settings ?? [], ['ad_state' => $state]),
        ])->save();

        return response()->json([
            'asset_uuid' => $asset->uuid,
            'image_url' => $this->assetService->signedUrl($asset),
            'image_prompt' => $prompt,
            'ad_state' => $this->hydrateUrls($state, $user),
        ], 201);
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    private function hydrateUrls(array $state, User $user): array
    {
        $uuids = [];
        if (! empty($state['logo_asset_uuid'])) {
            $uuids[] = (string) $state['logo_asset_uuid'];
        }
        foreach ((array) ($state['beats'] ?? []) as $beat) {
            if (! empty($beat['media_asset_uuid'])) {
                $uuids[] = (string) $beat['media_asset_uuid'];
            }
            foreach ((array) ($beat['secondary_media_uuids'] ?? []) as $su) {
                $uuids[] = (string) $su;
            }
        }
        $uuids = array_values(array_unique(array_filter($uuids)));

        $assetsByUuid = $uuids === []
            ? collect()
            : Asset::query()->where('user_id', $user->id)->whereIn('uuid', $uuids)->get()->keyBy('uuid');

        $logoAsset = ! empty($state['logo_asset_uuid']) ? $assetsByUuid->get((string) $state['logo_asset_uuid']) : null;
        $state['logo_url'] = $logoAsset ? $this->assetService->signedUrl($logoAsset) : null;

        if (is_array($state['beats'] ?? null)) {
            $state['beats'] = array_map(function ($beat) use ($assetsByUuid) {
                if (! is_array($beat)) {
                    return $beat;
                }
                $main = ! empty($beat['media_asset_uuid']) ? $assetsByUuid->get((string) $beat['media_asset_uuid']) : null;
                $beat['media_url'] = $main ? $this->assetService->signedUrl($main) : null;
                if ($main !== null) {
                    $beat['media_is_video'] = $main->kind === AssetKind::Video;
                }

                $secUrls = [];
                foreach ((array) ($beat['secondary_media_uuids'] ?? []) as $su) {
                    $sa = $assetsByUuid->get((string) $su);
                    if ($sa !== null) {
                        $secUrls[] = [
                            'uuid' => $sa->uuid,
                            'url' => $this->assetService->signedUrl($sa),
                            'is_video' => $sa->kind === AssetKind::Video,
                        ];
                    }
                }
                $beat['secondary_media_urls'] = $secUrls;

                return $beat;
            }, $state['beats']);
        }

        return $state;
    }
}
