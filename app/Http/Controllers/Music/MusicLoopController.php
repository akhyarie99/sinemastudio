<?php

declare(strict_types=1);

namespace App\Http\Controllers\Music;

use App\Domain\Music\Loop\MusicLoopOverlayGenerator;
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

        // Map human-readable labels from Album tracks / Storyboard shots so dropdown avoids cryptic UUIDs
        $assetLabels = [];
        MusicAlbumTrack::query()
            ->whereHas('album', fn ($q) => $q->where('user_id', $user->id))
            ->with('album:id,title')
            ->latest('id')
            ->limit(80)
            ->get()
            ->each(function (MusicAlbumTrack $track) use (&$assetLabels): void {
                $albTitle = trim((string) ($track->album?->title ?? 'Album'));
                $trkTitle = trim((string) ($track->title ?: "Track {$track->position}"));
                if (! empty($track->rendered_clip_asset_id)) {
                    $assetLabels[(int) $track->rendered_clip_asset_id] ??= "MV: {$trkTitle} ({$albTitle})";
                }
                if (! empty($track->thumbnail_asset_id)) {
                    $assetLabels[(int) $track->thumbnail_asset_id] ??= "Cover: {$trkTitle} ({$albTitle})";
                }
                if (is_array($track->video_clips)) {
                    foreach ($track->video_clips as $cIdx => $clip) {
                        $shotNum = ((int) $cIdx) + 1;
                        if (! empty($clip['image_asset_id'])) {
                            $assetLabels[(int) $clip['image_asset_id']] ??= "{$trkTitle} — Shot {$shotNum} ({$albTitle})";
                        }
                        if (! empty($clip['video_asset_id'])) {
                            $assetLabels[(int) $clip['video_asset_id']] ??= "I2V {$trkTitle} — Shot {$shotNum} ({$albTitle})";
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
            ->each(function (Shot $shot) use (&$assetLabels): void {
                $projTitle = Str::limit(trim((string) ($shot->scene?->project?->title ?? 'Proyek Studio')), 40);
                $shotTitle = Str::limit(trim((string) ($shot->title ?: "Shot {$shot->position}")), 35);
                if (! empty($shot->image_asset_id)) {
                    $assetLabels[(int) $shot->image_asset_id] ??= "{$projTitle} — {$shotTitle}";
                }
                if (! empty($shot->video_asset_id)) {
                    $assetLabels[(int) $shot->video_asset_id] ??= "Video {$projTitle} — {$shotTitle}";
                }
            });

        // Available visuals (Image-to-Video & uploaded videos / images)
        $visualAssets = Asset::query()
            ->where('user_id', $user->id)
            ->whereIn('kind', [AssetKind::Video->value, AssetKind::Image->value, AssetKind::Ref->value])
            ->whereNull('purged_from_vps_at')
            ->latest('id')
            ->limit(40)
            ->get()
            ->map(function (Asset $a) use ($assetLabels): array {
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

                return [
                    'uuid' => $a->uuid,
                    'kind' => $a->kind->value,
                    'mime' => $a->mime,
                    'name' => $name,
                    'duration_ms' => $a->duration_ms,
                    'width' => $a->width,
                    'height' => $a->height,
                    'url' => $this->assetService->signedUrl($a),
                ];
            })
            ->values()
            ->all();

        // Available audios: MuGen generated tracks + uploaded audio assets
        $mugenAudios = MusicFile::query()
            ->whereHas('generation', fn ($q) => $q->where('user_id', $user->id)->where('status', 'completed'))
            ->with(['asset', 'generation'])
            ->latest('id')
            ->limit(40)
            ->get()
            ->filter(fn (MusicFile $f): bool => $f->asset !== null && $f->asset->purged_from_vps_at === null)
            ->map(fn (MusicFile $f): array => [
                'asset_uuid' => $f->asset->uuid,
                'title' => trim((string) ($f->generation->title ?: 'Lagu MuGen'))." (Varian {$f->variant})",
                'styles' => $f->generation->styles,
                'duration_seconds' => $f->duration_seconds,
                'source' => 'mugen',
                'url' => $this->assetService->signedUrl($f->asset),
            ])
            ->values()
            ->all();

        $uploadedAudios = Asset::query()
            ->where('user_id', $user->id)
            ->whereIn('kind', [AssetKind::Audio->value, AssetKind::Bgm->value])
            ->where('source', AssetSource::Upload->value)
            ->whereNull('purged_from_vps_at')
            ->latest('id')
            ->limit(25)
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

        // Album presets (quick-select whole album audio + first ready clip)
        $albumPresets = MusicAlbum::query()
            ->where('user_id', $user->id)
            ->with(['tracks.selectedMusicFile.asset', 'tracks.generations.files.asset'])
            ->latest('id')
            ->limit(12)
            ->get()
            ->map(function (MusicAlbum $album): ?array {
                $audioUuids = [];
                $visualUuid = null;
                foreach ($album->tracks as $t) {
                    $mf = $t->selectedMusicFile ?? $t->generations->first()?->files?->first();
                    if ($mf !== null && $mf->asset !== null && $mf->asset->purged_from_vps_at === null) {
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

        return response()->json([
            'jobs' => $jobs,
            'library' => [
                'visuals' => $visualAssets,
                'audios' => array_merge($mugenAudios, $uploadedAudios),
                'album_presets' => $albumPresets,
                'overlays' => $logosAndOverlays,
            ],
        ]);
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
            'visual_loop_mode' => ['nullable', 'in:boomerang,forward'],
            'ambience' => ['nullable', 'in:none,rain,ocean,fireplace,night'],
            'ambience_volume' => ['nullable', 'integer', 'min:5', 'max:50'],
            'anti_claim' => ['nullable', 'boolean'],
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
