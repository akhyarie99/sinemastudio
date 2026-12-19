<?php

declare(strict_types=1);

namespace App\Http\Controllers\Music;

use App\Domain\Music\Loop\MusicLoopAtmosphereGenerator;
use App\Domain\Music\Loop\MusicLoopElementGenerator;
use App\Domain\Music\Loop\MusicLoopOverlayGenerator;
use App\Enums\ApiKeyProvider;
use App\Enums\AssetKind;
use App\Enums\AssetSource;
use App\Http\Controllers\Controller;
use App\Jobs\RunMusicLoopJob;
use App\Models\Asset;
use App\Models\MusicAlbum;
use App\Models\MusicAlbumTrack;
use App\Models\MusicFile;
use App\Models\MusicLoopJob;
use App\Models\Shot;
use App\Models\User;
use App\Models\UserApiKey;
use App\Providers\Ai\CloudflareImageProvider;
use App\Services\Keys\KeyPool;
use App\Services\Studio\AssetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class MusicLoopController extends Controller
{
    public function __construct(
        private readonly AssetService $assetService,
        private readonly MusicLoopAtmosphereGenerator $atmosphereGenerator,
        private readonly CloudflareImageProvider $cloudflareImage,
        private readonly KeyPool $keyPool,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $jobs = MusicLoopJob::query()
            ->where('user_id', $user->id)
            ->with('outputAsset')
            ->latest('id')
            ->limit(25)
            ->get()
            ->map(fn (MusicLoopJob $job): array => $this->serializeJob($job))
            ->values()
            ->all();

        if ($request->boolean('jobs_only')) {
            return response()->json([
                'jobs' => $jobs,
            ]);
        }

        // Map human-readable labels from Album tracks / Storyboard shots so dropdown avoids cryptic UUIDs
        $assetLabels = [];
        $musicAssetIds = [];
        $storyAssetIds = [];

        MusicAlbumTrack::query()
            ->whereHas('album', fn ($q) => $q->where('user_id', $user->id))
            ->with('album:id,title')
            ->latest('id')
            ->limit(80)
            ->get()
            ->each(function (MusicAlbumTrack $track) use (&$assetLabels, &$musicAssetIds): void {
                $albTitle = trim((string) ($track->album?->title ?? 'Album'));
                $trkTitle = trim((string) ($track->title ?: "Track {$track->position}"));
                if (! empty($track->rendered_clip_asset_id)) {
                    $id = (int) $track->rendered_clip_asset_id;
                    $assetLabels[$id] ??= "MV: {$trkTitle} ({$albTitle})";
                    $musicAssetIds[$id] = true;
                }
                if (! empty($track->thumbnail_asset_id)) {
                    $id = (int) $track->thumbnail_asset_id;
                    $assetLabels[$id] ??= "Cover: {$trkTitle} ({$albTitle})";
                    $musicAssetIds[$id] = true;
                }
                if (is_array($track->video_clips)) {
                    foreach ($track->video_clips as $cIdx => $clip) {
                        $shotNum = ((int) $cIdx) + 1;
                        if (! empty($clip['image_asset_id'])) {
                            $id = (int) $clip['image_asset_id'];
                            $assetLabels[$id] ??= "{$trkTitle} — Shot {$shotNum} ({$albTitle})";
                            $musicAssetIds[$id] = true;
                        }
                        if (! empty($clip['video_asset_id'])) {
                            $id = (int) $clip['video_asset_id'];
                            $assetLabels[$id] ??= "I2V {$trkTitle} — Shot {$shotNum} ({$albTitle})";
                            $musicAssetIds[$id] = true;
                        }
                    }
                }
            });

        Shot::query()
            ->whereHas('scene.project', fn ($q) => $q->where('user_id', $user->id))
            ->with('scene.project:id,title')
            ->latest('id')
            ->limit(100)
            ->get()
            ->each(function (Shot $shot) use (&$assetLabels, &$storyAssetIds): void {
                $projTitle = Str::limit(trim((string) ($shot->scene?->project?->title ?? 'Proyek Studio')), 40);
                $shotTitle = Str::limit(trim((string) ($shot->title ?: "Shot {$shot->position}")), 35);
                if (! empty($shot->image_asset_id)) {
                    $id = (int) $shot->image_asset_id;
                    $assetLabels[$id] ??= "{$projTitle} — {$shotTitle}";
                    $storyAssetIds[$id] = true;
                }
                if (! empty($shot->video_asset_id)) {
                    $id = (int) $shot->video_asset_id;
                    $assetLabels[$id] ??= "Video {$projTitle} — {$shotTitle}";
                    $storyAssetIds[$id] = true;
                }
            });

        // Available visuals (Image-to-Video & uploaded videos / images)
        $visualAssets = Asset::query()
            ->where('user_id', $user->id)
            ->whereIn('kind', [AssetKind::Video->value, AssetKind::Image->value, AssetKind::Ref->value])
            ->whereNull('purged_from_vps_at')
            ->latest('id')
            ->limit(60)
            ->get()
            ->map(function (Asset $a) use ($assetLabels, $musicAssetIds, $storyAssetIds): array {
                $meta = is_array($a->meta) ? $a->meta : [];
                $tz = (string) config('studio.timezone', 'Asia/Jakarta');
                $dateLabel = $a->created_at?->timezone($tz)->format('d M H:i');

                $name = null;
                foreach (['original_name', 'title', 'track_title', 'shot_title'] as $k) {
                    if (! empty($meta[$k]) && is_string($meta[$k])) {
                        $name = trim($meta[$k]);
                        break;
                    }
                }
                if (! $name && isset($assetLabels[$a->id])) {
                    $name = $assetLabels[$a->id];
                }
                if (! $name && ! empty($meta['prompt']) && is_string($meta['prompt'])) {
                    $name = Str::limit(trim($meta['prompt']), 55);
                }
                if (! $name) {
                    $prefix = $a->kind === AssetKind::Video ? 'Video Studio' : 'Gambar Studio';
                    $name = "{$prefix} #{$a->id}".($dateLabel ? " ({$dateLabel} WIB)" : '');
                }

                $isStory = isset($storyAssetIds[$a->id]) && ! isset($musicAssetIds[$a->id]) && ($meta['loop_category'] ?? '') !== 'music' && $a->source !== AssetSource::Upload;
                $category = $isStory ? 'story' : 'music';

                return [
                    'uuid' => $a->uuid,
                    'kind' => $a->kind->value,
                    'mime' => $a->mime,
                    'name' => $name,
                    'category' => $category,
                    'duration_ms' => $a->duration_ms,
                    'width' => $a->width,
                    'height' => $a->height,
                    'url' => $this->assetService->signedUrl($a),
                ];
            })
            ->sortBy(fn (array $v): int => $v['category'] === 'music' ? 0 : 1)
            ->values()
            ->all();

        // Available audios: MuGen generated tracks + uploaded audio assets
        $requestedAudioUuid = trim((string) $request->query('audio_asset_uuid', ''));

        $mugenAudios = MusicFile::query()
            ->whereHas('generation', fn ($q) => $q->where('user_id', $user->id)->where('status', 'completed'))
            ->with(['asset', 'generation.albumTrack.album:id,title'])
            ->latest('id')
            ->limit(300)
            ->get()
            ->filter(fn (MusicFile $f): bool => $f->asset !== null && ($f->asset->purged_from_vps_at === null || ! empty($f->asset->drive_file_id)))
            ->map(function (MusicFile $f): array {
                $gen = $f->generation;
                $track = $gen?->albumTrack;
                $albumTitle = trim((string) ($track?->album?->title ?? ''));
                $baseTitle = trim((string) ($track?->title ?: $gen?->title ?: 'Lagu MuGen'));
                $prefix = $albumTitle !== ''
                    ? '['.$albumTitle.' #'.str_pad((string) max(1, (int) ($track?->position ?? 1)), 2, '0', STR_PAD_LEFT).'] '
                    : '';

                return [
                    'asset_uuid' => $f->asset->uuid,
                    'title' => "{$prefix}{$baseTitle} (Varian {$f->variant})",
                    'styles' => $gen?->styles,
                    'duration_seconds' => $f->duration_seconds,
                    'source' => 'mugen',
                    'url' => $this->assetService->signedUrl($f->asset),
                ];
            })
            ->values()
            ->all();

        $uploadedAudios = Asset::query()
            ->where('user_id', $user->id)
            ->whereIn('kind', [AssetKind::Audio->value, AssetKind::Bgm->value])
            ->where('source', AssetSource::Upload->value)
            ->whereNull('purged_from_vps_at')
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(fn (Asset $a): array => [
                'asset_uuid' => $a->uuid,
                'title' => (string) ($a->meta['original_name'] ?? basename($a->path)),
                'styles' => 'Upload Mandiri',
                'duration_seconds' => $a->duration_ms ? (int) round($a->duration_ms / 1000) : null,
                'source' => 'upload',
                'url' => $this->assetService->signedUrl($a),
            ])
            ->values()
            ->all();

        $mergedAudios = array_merge($mugenAudios, $uploadedAudios);

        // Guarantee a specifically linked ?audio_asset_uuid= track is always present & selectable even if older than limit(300)
        if ($requestedAudioUuid !== '' && ! collect($mergedAudios)->contains('asset_uuid', $requestedAudioUuid)) {
            $reqAsset = Asset::query()->where('uuid', $requestedAudioUuid)->where('user_id', $user->id)->first();
            if ($reqAsset !== null) {
                $mf = MusicFile::query()->with('generation.albumTrack.album:id,title')->where('asset_id', $reqAsset->id)->first();
                $track = $mf?->generation?->albumTrack;
                $albumTitle = trim((string) ($track?->album?->title ?? ''));
                $baseTitle = trim((string) ($track?->title ?: $mf?->generation?->title ?: ($reqAsset->meta['title'] ?? basename($reqAsset->path))));
                $variantLabel = $mf !== null ? " (Varian {$mf->variant})" : '';
                $prefix = $albumTitle !== '' && $track !== null
                    ? '['.$albumTitle.' #'.str_pad((string) max(1, (int) $track->position), 2, '0', STR_PAD_LEFT).'] '
                    : '';

                array_unshift($mergedAudios, [
                    'asset_uuid' => $reqAsset->uuid,
                    'title' => "{$prefix}{$baseTitle}{$variantLabel}",
                    'styles' => $mf?->generation?->styles,
                    'duration_seconds' => $mf?->duration_seconds ?: ($reqAsset->duration_ms ? (int) round($reqAsset->duration_ms / 1000) : null),
                    'source' => $mf !== null ? 'mugen' : 'upload',
                    'url' => $this->assetService->signedUrl($reqAsset),
                ]);
            }
        }

        // Album presets (quick-select whole album audio + first ready clip)
        $albumPresets = MusicAlbum::query()
            ->where('user_id', $user->id)
            ->with(['tracks.selectedMusicFile.asset', 'tracks.generations.files.asset'])
            ->latest('id')
            ->limit(30)
            ->get()
            ->map(function (MusicAlbum $album): ?array {
                $audioUuids = [];
                $visualUuid = null;
                foreach ($album->tracks as $t) {
                    $mf = $t->selectedMusicFile ?? $t->generations->first()?->files?->first();
                    if ($mf !== null && $mf->asset !== null && ($mf->asset->purged_from_vps_at === null || ! empty($mf->asset->drive_file_id))) {
                        $audioUuids[] = $mf->asset->uuid;
                    }
                    if ($visualUuid === null && is_array($t->video_clips)) {
                        foreach ($t->video_clips as $clip) {
                            if (! empty($clip['video_asset_id'])) {
                                $va = Asset::query()->find((int) $clip['video_asset_id']);
                                if ($va !== null && $va->purged_from_vps_at === null) {
                                    $visualUuid = $va->uuid;
                                    break;
                                }
                            }
                        }
                    }
                }
                if ($audioUuids === []) {
                    return null;
                }

                return [
                    'uuid' => $album->uuid,
                    'title' => $album->title,
                    'track_count' => count($audioUuids),
                    'audio_asset_uuids' => $audioUuids,
                    'suggested_visual_uuid' => $visualUuid,
                ];
            })
            ->filter()
            ->values()
            ->all();

        $logosAndOverlays = Asset::query()
            ->where('user_id', $user->id)
            ->whereIn('kind', [AssetKind::Logo->value, AssetKind::Image->value, AssetKind::Ref->value, AssetKind::Video->value])
            ->whereNull('purged_from_vps_at')
            ->latest('id')
            ->limit(30)
            ->get()
            ->map(fn (Asset $a): array => [
                'uuid' => $a->uuid,
                'kind' => $a->kind->value,
                'mime' => $a->mime,
                'name' => (string) ($a->meta['original_name'] ?? basename($a->path)),
                'url' => $this->assetService->signedUrl($a),
            ])
            ->values()
            ->all();

        $atmospherePresets = collect(MusicLoopAtmosphereGenerator::PRESETS)
            ->map(fn (array $meta, string $id): array => [
                'id' => $id,
                'label' => $meta['label'],
                'description' => $meta['description'],
            ])
            ->values()
            ->all();

        $elementPresets = collect(MusicLoopElementGenerator::PRESETS)
            ->map(fn (array $meta, string $id): array => [
                'id' => $id,
                'label' => $meta['label'],
                'description' => $meta['description'],
                'default_scale_pct' => $meta['default_scale_pct'],
            ])
            ->values()
            ->all();

        return response()->json([
            'jobs' => $jobs,
            'library' => [
                'visuals' => $visualAssets,
                'audios' => $mergedAudios,
                'album_presets' => $albumPresets,
                'overlays' => $logosAndOverlays,
                'atmosphere_presets' => $atmospherePresets,
                'element_presets' => $elementPresets,
            ],
        ]);
    }

    public function createPresetVisual(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'preset' => ['required', 'string', Rule::in(array_keys(MusicLoopAtmosphereGenerator::PRESETS))],
            'aspect_ratio' => ['nullable', 'in:16:9,9:16,1:1'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $aspect = (string) ($validated['aspect_ratio'] ?? '16:9');
        $rendered = $this->atmosphereGenerator->render((string) $validated['preset'], $aspect);

        $asset = $this->assetService->storeBytes(
            user: $user,
            bytes: $rendered['bytes'],
            kind: AssetKind::Image,
            source: AssetSource::External,
            mime: 'image/png',
            extension: 'png',
            width: $rendered['width'],
            height: $rendered['height'],
            meta: [
                'original_name' => "{$rendered['label']} ({$aspect})",
                'loop_category' => 'music',
                'atmosphere_preset' => $validated['preset'],
            ],
        );

        return response()->json([
            'asset' => [
                'uuid' => $asset->uuid,
                'kind' => $asset->kind->value,
                'mime' => $asset->mime,
                'name' => (string) ($asset->meta['original_name'] ?? $rendered['label']),
                'category' => 'music',
                'duration_ms' => null,
                'width' => $asset->width,
                'height' => $asset->height,
                'url' => $this->assetService->signedUrl($asset),
            ],
            'message' => "Latar atmosfer \"{$rendered['label']}\" siap dipakai & tampil di Preview.",
        ], 201);
    }

    public function generateAiVisual(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'style' => ['required', 'in:auto,nature,gradient,retro_lofi,luxury_lounge,cozy_cafe'],
            'aspect_ratio' => ['nullable', 'in:16:9,9:16,1:1'],
            'music_title' => ['nullable', 'string', 'max:200'],
            'music_styles' => ['nullable', 'string', 'max:250'],
            'ambience' => ['nullable', 'string', 'max:40'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $style = (string) $validated['style'];
        $aspect = (string) ($validated['aspect_ratio'] ?? '16:9');
        $musicTitle = trim((string) ($validated['music_title'] ?? ''));
        $musicStyles = trim((string) ($validated['music_styles'] ?? ''));
        $ambience = trim((string) ($validated['ambience'] ?? ''));

        $promptEn = $this->buildRelaxationVisualPrompt($style, $musicTitle, $musicStyles, $ambience);

        $imgResult = $this->keyPool->runWithRotation(
            $user,
            ApiKeyProvider::Cloudflare,
            fn (UserApiKey $key) => $this->cloudflareImage->generate($promptEn, $aspect, null, $key),
        );

        $styleLabel = match ($style) {
            'nature' => '🌿 Pemandangan',
            'gradient' => '🌌 Atmosfer Gradien',
            'retro_lofi' => '🌆 Retro Lo-Fi',
            'luxury_lounge' => '🏨 Luxury Lounge',
            'cozy_cafe' => '☕ Kafe Bossa Nova',
            default => '✨ Visual Musik',
        };
        $shortTitle = Str::limit($musicTitle !== '' ? $musicTitle : 'Relaksasi', 40);

        $asset = $this->assetService->storeBytes(
            user: $user,
            bytes: $imgResult->bytes,
            kind: AssetKind::Image,
            source: AssetSource::Cloudflare,
            mime: $imgResult->mime,
            extension: $imgResult->extension,
            width: $imgResult->width,
            height: $imgResult->height,
            meta: [
                'original_name' => "{$styleLabel} — {$shortTitle}",
                'loop_category' => 'music',
                'prompt' => $promptEn,
            ],
        );

        return response()->json([
            'asset' => [
                'uuid' => $asset->uuid,
                'kind' => $asset->kind->value,
                'mime' => $asset->mime,
                'name' => (string) ($asset->meta['original_name'] ?? $shortTitle),
                'category' => 'music',
                'duration_ms' => null,
                'width' => $asset->width,
                'height' => $asset->height,
                'url' => $this->assetService->signedUrl($asset),
            ],
            'prompt_used' => $promptEn,
            'message' => 'Visual AI khusus musik berhasil dibuat & langsung masuk ke Preview!',
        ], 201);
    }

    private function buildRelaxationVisualPrompt(string $style, string $musicTitle, string $musicStyles, string $ambience): string
    {
        if ($style === 'luxury_lounge') {
            return 'opulent luxury hotel lobby lounge interior at twilight night, towering dark marble columns, warm golden chandelier glow, modern fireplace on the side, floor-to-ceiling panoramic city skyline sunset windows, cozy leather sofas and glowing table candles, architectural digest cinematic lighting, strictly empty interior, no people, no faces, no text, no watermark, 4k photorealistic';
        }
        if ($style === 'cozy_cafe') {
            return 'warm sunlit autumn European outdoor coffee shop corner at golden hour, cozy wooden tables with steaming coffee cups, hanging green ivy plants and autumn maple trees, glowing espresso bar interior, cobblestone sidewalk dappled sunlight, serene bossa nova jazz atmosphere, painterly ultra-detailed digital art, strictly empty cafe, no people, no faces, no text, no watermark, 4k';
        }

        $contextText = strtolower(trim("{$musicTitle} {$musicStyles} {$ambience}"));

        // Extract mood/scenery cues from the music title, genre, and ambience
        $sceneryCues = [];
        if (str_contains($contextText, 'tide') || str_contains($contextText, 'ocean') || str_contains($contextText, 'sea') || str_contains($contextText, 'wave')) {
            $sceneryCues[] = 'calm ocean shoreline at twilight with gentle reflective water and soft misty horizon';
        }
        if (str_contains($contextText, 'dusk') || str_contains($contextText, 'sunset') || str_contains($contextText, 'horizon')) {
            $sceneryCues[] = 'warm golden-amber and deep indigo dusk sky reflected over still mirror lake';
        }
        if (str_contains($contextText, 'rain') || str_contains($contextText, 'hujan') || str_contains($contextText, 'study')) {
            $sceneryCues[] = 'cozy quiet rain atmosphere outside warm window overlooking misty twilight hills';
        }
        if (str_contains($contextText, 'forest') || str_contains($contextText, 'nature') || str_contains($contextText, 'mountain')) {
            $sceneryCues[] = 'tranquil misty pine forest and layered mountains bathed in soft morning light';
        }
        if (str_contains($contextText, 'sleep') || str_contains($contextText, 'night') || str_contains($contextText, 'star') || str_contains($contextText, 'moon') || str_contains($contextText, 'malam')) {
            $sceneryCues[] = 'serene starry midnight sky with soft glowing crescent moon and gentle aurora mist';
        }
        if (str_contains($contextText, 'lofi') || str_contains($contextText, 'lo-fi') || str_contains($contextText, 'jazz') || str_contains($contextText, 'cafe')) {
            $sceneryCues[] = 'warm atmospheric lofi aesthetic window view with soft amber lamp glow and rainy twilight skyline';
        }

        $cue = $sceneryCues !== []
            ? implode(', ', array_slice($sceneryCues, 0, 2))
            : 'peaceful misty mountain lake at twilight dusk with soft warm amber and deep indigo sky';

        $styleDirective = match ($style) {
            'nature' => 'ultra-serene cinematic nature landscape photography, wide-angle scenic view, soft atmospheric depth, tranquil water reflection, peaceful nature',
            'gradient' => 'ethereal minimalist atmospheric gradient sky, smooth aurora light waves, soft dreamy bokeh mist, calming ambient color transition over distant horizon',
            'retro_lofi' => 'nostalgic retro anime lofi animation background art, Studio Ghibli / 90s cozy lo-fi aesthetic, warm amber glow and violet dusk sky, tranquil painterly scenery',
            default => (str_contains($contextText, 'lofi') || str_contains($contextText, 'retro') || str_contains($contextText, 'jazz'))
                ? 'cozy retro lofi animated background aesthetic, warm painterly twilight scenery, soothing ambient mood'
                : 'cinematic serene atmospheric scenery with soft gradient sky and calming landscape horizon',
        };

        return "{$cue}, {$styleDirective}, strictly empty scenery, no people, no human figures, no human faces, no portraits, no text, no watermark, no logo, soothing color palette, 4k calm composition";
    }

    public function uploadAsset(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'role' => ['required', 'in:visual,audio,overlay,logo'],
            'file' => ['required', 'file', 'max:102400'], // up to 100 MB
        ]);

        /** @var User $user */
        $user = $request->user();
        $file = $request->file('file');
        $mime = (string) ($file->getMimeType() ?: $file->getClientMimeType());

        $kind = match ($validated['role']) {
            'audio' => AssetKind::Audio,
            'logo' => AssetKind::Logo,
            'visual', 'overlay' => str_starts_with($mime, 'video/') ? AssetKind::Video : AssetKind::Image,
        };

        // For large video uploads (>15 MB), stream from temp path directly rather than reading entire file into RAM
        if ($kind === AssetKind::Video && (int) ($file->getSize() ?: 0) > 15 * 1024 * 1024) {
            $ext = strtolower($file->getClientOriginalExtension() ?: 'mp4');
            $asset = $this->assetService->storeLocalFile(
                user: $user,
                localFilePath: $file->getRealPath(),
                kind: AssetKind::Video,
                source: AssetSource::Upload,
                mime: $mime ?: 'video/mp4',
                extension: $ext,
                meta: ['original_name' => $file->getClientOriginalName()],
            );
        } else {
            $asset = $this->assetService->storeUploadedFile($user, $file, $kind);
            $asset->forceFill([
                'meta' => array_merge($asset->meta ?? [], ['original_name' => $file->getClientOriginalName()]),
            ])->save();
        }

        return response()->json([
            'asset' => [
                'uuid' => $asset->uuid,
                'kind' => $asset->kind->value,
                'mime' => $asset->mime,
                'name' => (string) ($asset->meta['original_name'] ?? basename($asset->path)),
                'duration_ms' => $asset->duration_ms,
                'url' => $this->assetService->signedUrl($asset),
            ],
        ], 201);
    }

    public function store(Request $request): JsonResponse
    {
        /** @var array<string, mixed> $validated */
        $validated = $request->validate([
            'title' => ['required', 'string', 'min:2', 'max:150'],
            'visual_asset_uuid' => ['required', 'uuid'],
            'audio_asset_uuids' => ['required', 'array', 'min:1', 'max:20'],
            'audio_asset_uuids.*' => ['required', 'uuid'],
            'target_duration_minutes' => ['required', 'integer', 'min:10', 'max:600'],
            'aspect_ratio' => ['nullable', 'in:16:9,9:16,1:1'],
            'render_profile' => ['required', 'in:compact_720p,sharp_1080p,stream_copy_raw'],
            'visual_loop_mode' => ['nullable', 'in:static,boomerang,forward,zoom_out,pan_lr,pan_ud,cinematic_float,pulse_glow,random'],
            'ambience' => ['nullable', 'in:none,rain,ocean,fireplace,night'],
            'ambience_volume' => ['nullable', 'integer', 'min:5', 'max:50'],
            'anti_claim' => ['nullable', 'boolean'],
            'seamless_audio_loop' => ['nullable', 'boolean'],
            'built_in_overlays' => ['nullable', 'array', 'max:5'],
            'built_in_overlays.*' => ['string', Rule::in(MusicLoopOverlayGenerator::PRESETS)],
            'builtin_overlay_opacity' => ['nullable', 'integer', 'min:25', 'max:100'],
            'custom_overlay_asset_uuid' => ['nullable', 'uuid'],
            'custom_overlay_opacity' => ['nullable', 'integer', 'min:10', 'max:100'],
            'custom_overlay_position' => ['nullable', 'in:full,c,tr,tl,br,bl,tc,bc'],
            'custom_overlay_scale_pct' => ['nullable', 'integer', 'min:15', 'max:100'],
            'custom_overlay_blend' => ['nullable', 'in:screen,normal'],
            'logo_asset_uuid' => ['nullable', 'uuid'],
            'logo_position' => ['nullable', 'in:tr,tl,br,bl,tc,c'],
            'logo_scale_pct' => ['nullable', 'integer', 'min:5', 'max:35'],
            'logo_opacity' => ['nullable', 'integer', 'min:15', 'max:100'],
            'visualizer_style' => ['nullable', 'in:none,bars,wave,cline'],
            'visualizer_color' => ['nullable', 'string', 'max:16'],
            'visualizer_position' => ['nullable', 'in:bc,c,tc'],
            'visualizer_opacity' => ['nullable', 'integer', 'min:25', 'max:100'],
            'element_layers' => ['nullable', 'array', 'max:12'],
            'element_layers.*.kind' => ['required_with:element_layers', 'in:preset,custom'],
            'element_layers.*.preset' => ['nullable', 'string', Rule::in(array_keys(MusicLoopElementGenerator::PRESETS))],
            'element_layers.*.asset_uuid' => ['nullable', 'uuid'],
            'element_layers.*.label' => ['nullable', 'string', 'max:80'],
            'element_layers.*.x_pct' => ['required_with:element_layers', 'numeric', 'min:0', 'max:100'],
            'element_layers.*.y_pct' => ['required_with:element_layers', 'numeric', 'min:0', 'max:100'],
            'element_layers.*.scale_pct' => ['required_with:element_layers', 'numeric', 'min:4', 'max:80'],
            'element_layers.*.opacity' => ['required_with:element_layers', 'integer', 'min:15', 'max:100'],
            'element_layers.*.blend' => ['nullable', 'in:normal,screen'],
            'element_layers.*.speed' => ['nullable', 'numeric', 'min:0.3', 'max:2.5'],
            'auto_drive_cleanup' => ['nullable', 'boolean'],
        ]);

        /** @var User $user */
        $user = $request->user();

        // Ownership checks
        $visualOwned = Asset::query()->where('uuid', $validated['visual_asset_uuid'])->where('user_id', $user->id)->exists();
        if (! $visualOwned) {
            return response()->json(['message' => 'Asset visual tidak ditemukan di akun Anda.'], 422);
        }
        $audioCount = Asset::query()->whereIn('uuid', $validated['audio_asset_uuids'])->where('user_id', $user->id)->count();
        if ($audioCount === 0) {
            return response()->json(['message' => 'Asset audio tidak ditemukan di akun Anda.'], 422);
        }

        foreach (['custom_overlay_asset_uuid', 'logo_asset_uuid'] as $optKey) {
            if (! empty($validated[$optKey])) {
                $exists = Asset::query()->where('uuid', $validated[$optKey])->where('user_id', $user->id)->exists();
                if (! $exists) {
                    return response()->json(['message' => "Asset {$optKey} tidak valid."], 422);
                }
            }
        }

        $sanitizedElements = [];
        foreach ((array) ($validated['element_layers'] ?? []) as $layer) {
            $kind = (string) ($layer['kind'] ?? 'preset');
            if ($kind === 'custom') {
                $elUuid = (string) ($layer['asset_uuid'] ?? '');
                if ($elUuid === '' || ! Asset::query()->where('uuid', $elUuid)->where('user_id', $user->id)->exists()) {
                    return response()->json(['message' => 'Asset elemen layer kustom tidak valid.'], 422);
                }
            } elseif (empty($layer['preset'])) {
                continue;
            }
            $sanitizedElements[] = [
                'kind' => $kind,
                'preset' => $kind === 'preset' ? (string) $layer['preset'] : null,
                'asset_uuid' => $kind === 'custom' ? (string) ($layer['asset_uuid'] ?? '') : null,
                'label' => mb_substr(trim((string) ($layer['label'] ?? 'Elemen')), 0, 80),
                'x_pct' => round((float) $layer['x_pct'], 2),
                'y_pct' => round((float) $layer['y_pct'], 2),
                'scale_pct' => round((float) $layer['scale_pct'], 1),
                'opacity' => (int) $layer['opacity'],
                'blend' => (string) ($layer['blend'] ?? 'normal'),
                'speed' => round((float) ($layer['speed'] ?? 1.0), 2),
            ];
        }

        $job = MusicLoopJob::query()->create([
            'user_id' => $user->id,
            'title' => trim((string) $validated['title']),
            'source_mode' => 'compose',
            'status' => 'queued',
            'progress' => 0,
            'stage_message' => 'Menunggu antrean render FFmpeg...',
            'target_duration_minutes' => (int) $validated['target_duration_minutes'],
            'render_profile' => (string) $validated['render_profile'],
            'config' => [
                'visual_asset_uuid' => $validated['visual_asset_uuid'],
                'audio_asset_uuids' => array_values($validated['audio_asset_uuids']),
                'aspect_ratio' => $validated['aspect_ratio'] ?? '16:9',
                'visual_loop_mode' => $validated['visual_loop_mode'] ?? 'boomerang',
                'ambience' => $validated['ambience'] ?? 'none',
                'ambience_volume' => (int) ($validated['ambience_volume'] ?? 18),
                'anti_claim' => (bool) ($validated['anti_claim'] ?? false),
                'seamless_audio_loop' => (bool) ($validated['seamless_audio_loop'] ?? true),
                'built_in_overlays' => array_values($validated['built_in_overlays'] ?? []),
                'builtin_overlay_opacity' => (int) ($validated['builtin_overlay_opacity'] ?? 75),
                'custom_overlay_asset_uuid' => $validated['custom_overlay_asset_uuid'] ?? null,
                'custom_overlay_opacity' => (int) ($validated['custom_overlay_opacity'] ?? 65),
                'custom_overlay_position' => $validated['custom_overlay_position'] ?? 'full',
                'custom_overlay_scale_pct' => (int) ($validated['custom_overlay_scale_pct'] ?? 100),
                'custom_overlay_blend' => $validated['custom_overlay_blend'] ?? 'screen',
                'logo_asset_uuid' => $validated['logo_asset_uuid'] ?? null,
                'logo_position' => $validated['logo_position'] ?? 'tr',
                'logo_scale_pct' => (int) ($validated['logo_scale_pct'] ?? 12),
                'logo_opacity' => (int) ($validated['logo_opacity'] ?? 90),
                'visualizer_style' => $validated['visualizer_style'] ?? 'none',
                'visualizer_color' => $validated['visualizer_color'] ?? '#fbbf24',
                'visualizer_position' => $validated['visualizer_position'] ?? 'bc',
                'visualizer_opacity' => (int) ($validated['visualizer_opacity'] ?? 85),
                'element_layers' => $sanitizedElements,
                'auto_drive_cleanup' => (bool) ($validated['auto_drive_cleanup'] ?? false),
            ],
        ]);

        RunMusicLoopJob::dispatch($job->id);

        return response()->json([
            'job' => $this->serializeJob($job),
            'message' => "Antrean render looping {$job->target_duration_minutes} menit dibuat!",
        ], 201);
    }

    /**
     * Extend a pre-rendered 1-cycle MP4 (e.g. from Visualizer Studio) to 1-10h via Stream-Copy.
     */
    public function storeFromVideo(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'min:2', 'max:150'],
            'target_duration_minutes' => ['required', 'integer', 'min:10', 'max:600'],
            'auto_drive_cleanup' => ['nullable', 'boolean'],
            'source_video_asset_uuid' => ['required_without:video', 'nullable', 'uuid'],
            'video' => ['required_without:source_video_asset_uuid', 'nullable', 'file', 'max:102400'],
        ]);

        /** @var User $user */
        $user = $request->user();

        if (! empty($validated['source_video_asset_uuid'])) {
            $sourceAsset = Asset::query()
                ->where('uuid', $validated['source_video_asset_uuid'])
                ->where('user_id', $user->id)
                ->first();
            if ($sourceAsset === null) {
                return response()->json(['message' => 'Asset video sumber tidak ditemukan.'], 422);
            }
        } else {
            $file = $request->file('video');
            $mime = (string) ($file->getMimeType() ?: 'video/mp4');
            $ext = strtolower($file->getClientOriginalExtension() ?: 'mp4');
            $sourceAsset = $this->assetService->storeLocalFile(
                user: $user,
                localFilePath: $file->getRealPath(),
                kind: AssetKind::Video,
                source: AssetSource::Upload,
                mime: $mime,
                extension: $ext,
                meta: ['original_name' => $file->getClientOriginalName(), 'visualizer_source' => true],
            );
        }

        $job = MusicLoopJob::query()->create([
            'user_id' => $user->id,
            'title' => trim((string) $validated['title']),
            'source_mode' => 'extend_video',
            'status' => 'queued',
            'progress' => 0,
            'stage_message' => 'Menunggu antrean perpanjangan Stream-Copy...',
            'target_duration_minutes' => (int) $validated['target_duration_minutes'],
            'render_profile' => 'stream_copy_raw',
            'config' => [
                'source_video_asset_uuid' => $sourceAsset->uuid,
                'auto_drive_cleanup' => (bool) ($validated['auto_drive_cleanup'] ?? false),
            ],
        ]);

        RunMusicLoopJob::dispatch($job->id);

        return response()->json([
            'job' => $this->serializeJob($job),
            'message' => "Video 1 siklus diterima! Sedang diperpanjang ke {$job->target_duration_minutes} menit dengan Stream-Copy.",
        ], 201);
    }

    public function show(Request $request, MusicLoopJob $loopJob): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if ($loopJob->user_id !== $user->id) {
            abort(403);
        }

        $loopJob->loadMissing('outputAsset');

        return response()->json([
            'job' => $this->serializeJob($loopJob),
        ]);
    }

    public function destroy(Request $request, MusicLoopJob $loopJob): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if ($loopJob->user_id !== $user->id) {
            abort(403);
        }

        DB::transaction(function () use ($loopJob, $user): void {
            $asset = $loopJob->outputAsset;
            if ($asset !== null) {
                $disk = Storage::disk($asset->disk);
                $bytes = max(0, (int) $asset->size_bytes);
                $wasOnVps = $asset->purged_from_vps_at === null && $disk->exists($asset->path);
                if ($wasOnVps) {
                    $disk->delete($asset->path);
                    /** @var User|null $locked */
                    $locked = User::query()->whereKey($user->id)->lockForUpdate()->first();
                    if ($locked !== null && $bytes > 0) {
                        $locked->storage_used_bytes = max(0, $locked->storage_used_bytes - $bytes);
                        $locked->save();
                    }
                }
                $asset->delete();
            }

            $loopJob->delete();
        });

        return response()->json(['deleted' => true]);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeJob(MusicLoopJob $job): array
    {
        $asset = $job->outputAsset;
        $hasLocalFile = $asset !== null
            && $asset->purged_from_vps_at === null
            && Storage::disk($asset->disk)->exists($asset->path);

        return [
            'uuid' => $job->uuid,
            'title' => $job->title,
            'source_mode' => $job->source_mode,
            'status' => $job->status,
            'progress' => $job->progress,
            'stage_message' => $job->stage_message,
            'target_duration_minutes' => $job->target_duration_minutes,
            'render_profile' => $job->render_profile,
            'config' => $job->config,
            'output_size_bytes' => $job->output_size_bytes,
            'output_duration_seconds' => $job->output_duration_seconds,
            'download_url' => $hasLocalFile && $asset !== null ? $this->assetService->signedUrl($asset) : null,
            'drive_web_url' => $job->drive_web_url ?: $asset?->drive_web_url,
            'auto_purged_from_vps' => $job->auto_purged_from_vps_at !== null,
            'error_message' => $job->error_message,
            'created_at' => $job->created_at?->toIso8601String(),
            'completed_at' => $job->completed_at?->toIso8601String(),
        ];
    }
}
