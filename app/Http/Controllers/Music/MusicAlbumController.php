<?php

declare(strict_types=1);

namespace App\Http\Controllers\Music;

use App\Domain\Music\Actions\CreateMusicGeneration;
use App\Domain\Music\Album\AlbumFfmpegRenderer;
use App\Domain\Music\Album\AlbumPlannerService;
use App\Domain\Music\Settings\MusicSettingsService;
use App\Enums\AssetKind;
use App\Enums\AssetSource;
use App\Exceptions\InsufficientCreditsException;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\Language;
use App\Models\MusicAlbum;
use App\Models\MusicAlbumTrack;
use App\Models\MusicFile;
use App\Models\MusicGeneration;
use App\Models\MusicStylePreset;
use App\Models\User;
use App\Models\VisualStyle;
use App\Services\Studio\AssetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Throwable;

final class MusicAlbumController extends Controller
{
    public function __construct(
        private readonly MusicSettingsService $settings,
        private readonly AlbumPlannerService $albumPlanner,
        private readonly AlbumFfmpegRenderer $albumRenderer,
        private readonly CreateMusicGeneration $createGeneration,
        private readonly AssetService $assetService,
    ) {
    }

    public function store(Request $request): JsonResponse
    {
        /** @var array{
         *     title: string,
         *     theme_idea: string,
         *     genre?: string|null,
         *     language_code?: string|null,
         *     aspect_ratio?: string|null,
         *     track_count: int,
         *     visual_style_id?: string|null,
         *     character_dna?: array<string, mixed>|null,
         *     auto_plan?: bool
         * } $validated */
        $validated = $request->validate([
            'title' => ['required', 'string', 'min:3', 'max:200'],
            'theme_idea' => ['required', 'string', 'min:5', 'max:5000'],
            'genre' => ['nullable', 'string', 'max:255'],
            'language_code' => ['nullable', 'string', 'max:16'],
            'aspect_ratio' => ['nullable', 'in:16:9,9:16,1:1'],
            'track_count' => ['required', 'integer', 'min:2', 'max:30'],
            'shots_per_track' => ['nullable', 'integer', 'min:0', 'max:12'],
            'visual_style_id' => ['nullable', 'string', 'max:64'],
            'character_dna' => ['nullable', 'array'],
            'auto_plan' => ['sometimes', 'boolean'],
        ]);

        /** @var User $user */
        $user = $request->user();

        $baseTitle = trim($validated['title']);
        $uniqueTitle = $baseTitle;
        $existingLower = $user->musicAlbums()->pluck('title')->map(fn (string $t): string => mb_strtolower(trim($t)))->all();
        if (in_array(mb_strtolower($uniqueTitle), $existingLower, true)) {
            $stripped = preg_replace('/\s*(?:—|-)?\s*Vol\.?\s*\d+$/i', '', $baseTitle) ?: $baseTitle;
            $vol = 2;
            while (in_array(mb_strtolower("{$stripped} — Vol. {$vol}"), $existingLower, true) && $vol < 99) {
                $vol++;
            }
            $uniqueTitle = Str::limit("{$stripped} — Vol. {$vol}", 200, '');
        }

        $album = MusicAlbum::query()->create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $user->id,
            'title' => $uniqueTitle,
            'theme_idea' => $validated['theme_idea'],
            'genre' => trim((string) ($validated['genre'] ?? 'Pop Balada')) ?: 'Pop Balada',
            'language_code' => trim((string) ($validated['language_code'] ?? 'id')) ?: 'id',
            'aspect_ratio' => $validated['aspect_ratio'] ?? '16:9',
            'track_count' => $validated['track_count'],
            'shots_per_track' => (int) ($validated['shots_per_track'] ?? 4),
            'visual_style_id' => $validated['visual_style_id'] ?? null,
            'character_dna' => $validated['character_dna'] ?? null,
            'status' => 'draft',
        ]);

        $planError = null;
        if (($validated['auto_plan'] ?? true) === true) {
            try {
                $album = $this->albumPlanner->generatePlan($user, $album);
            } catch (Throwable $e) {
                $planError = $e->getMessage();
            }
        }

        return response()->json([
            'album' => $this->serializeAlbum($album),
            'plan_error' => $planError,
            'message' => $planError
                ? "Album dibuat, namun penyusunan AI perlu diulang di studio: {$planError}"
                : 'Album berhasil dibuat beserta tracklist, lirik, dan prompt video klip!',
        ], 201);
    }

    public function show(Request $request, MusicAlbum $album): Response
    {
        Gate::authorize('view', $album);
        $this->settings->ensureDefaultSeedData();

        /** @var User $user */
        $user = $request->user();

        return Inertia::render('Music/AlbumShow', [
            'album' => $this->serializeAlbum($album),
            'music_config' => [
                'enabled' => $this->settings->isEnabled(),
                'paused' => $this->settings->isPaused(),
                'has_api_key' => $this->settings->hasApiKey(),
                'credit_cost' => $this->settings->creditCost(),
            ],
            'presets' => MusicStylePreset::query()->where('is_active', true)->orderBy('sort_order')->get(['id', 'name', 'styles', 'is_instrumental_default']),
            'visual_styles' => VisualStyle::query()->where('is_active', true)->orderBy('sort')->get(['slug', 'name', 'icon']),
            'languages' => Language::query()->where('is_active', true)->orderBy('id')->get(['code', 'name']),
            'youtube_channels' => $user->youtubeChannels()
                ->orderBy('channel_title')
                ->get()
                ->map(fn ($c): array => [
                    'uuid' => $c->uuid,
                    'channel_title' => $c->channel_title,
                    'channel_handle' => $c->channel_handle,
                    'category_tag' => $c->category_tag,
                    'default_privacy' => $c->default_privacy,
                    'thumbnail_url' => $c->thumbnail_url,
                ])
                ->values()
                ->all(),
        ]);
    }

    public function status(MusicAlbum $album): JsonResponse
    {
        Gate::authorize('view', $album);

        return response()->json([
            'album' => $this->serializeAlbum($album),
        ]);
    }

    public function generatePlan(Request $request, MusicAlbum $album): JsonResponse
    {
        Gate::authorize('update', $album);

        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'shots_per_track' => ['nullable', 'integer', 'min:0', 'max:12'],
        ]);
        if (isset($validated['shots_per_track'])) {
            $album->forceFill(['shots_per_track' => (int) $validated['shots_per_track']])->save();
        }

        try {
            $updated = $this->albumPlanner->generatePlan($user, $album);

            return response()->json([
                'album' => $this->serializeAlbum($updated),
                'message' => "Tracklist {$updated->track_count} lagu + prompt video klip berhasil disusun AI!",
            ]);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function generateAlbumSeo(Request $request, MusicAlbum $album): JsonResponse
    {
        Gate::authorize('update', $album);

        /** @var User $user */
        $user = $request->user();

        try {
            $updated = $this->albumPlanner->generateAlbumSeo($user, $album);

            return response()->json([
                'album' => $this->serializeAlbum($updated),
                'message' => 'Paket SEO YouTube Album (Judul, Deskripsi, Tag & Prompt Thumbnail) siap!',
            ]);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function generateAlbumThumbnail(Request $request, MusicAlbum $album): JsonResponse
    {
        Gate::authorize('update', $album);

        $validated = $request->validate([
            'prompt' => ['nullable', 'string', 'max:1500'],
        ]);

        /** @var User $user */
        $user = $request->user();

        try {
            $this->albumPlanner->generateAlbumThumbnail($user, $album, $validated['prompt'] ?? null);

            return response()->json([
                'album' => $this->serializeAlbum($album->fresh() ?? $album),
                'message' => 'Thumbnail Cover Album berhasil dibuat (Gratis via Cloudflare)!',
            ]);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function generateTrackSeo(Request $request, MusicAlbumTrack $track): JsonResponse
    {
        Gate::authorize('update', $track->album);

        /** @var User $user */
        $user = $request->user();

        try {
            $this->albumPlanner->generateTrackSeo($user, $track->album, $track);

            return response()->json([
                'album' => $this->serializeAlbum($track->album->fresh() ?? $track->album),
                'message' => "Paket SEO YouTube untuk Single MV #{$track->position} siap!",
            ]);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function generateTrackThumbnail(Request $request, MusicAlbumTrack $track): JsonResponse
    {
        Gate::authorize('update', $track->album);

        $validated = $request->validate([
            'prompt' => ['nullable', 'string', 'max:1500'],
        ]);

        /** @var User $user */
        $user = $request->user();

        try {
            $this->albumPlanner->generateTrackThumbnail($user, $track->album, $track, $validated['prompt'] ?? null);

            return response()->json([
                'album' => $this->serializeAlbum($track->album->fresh() ?? $track->album),
                'message' => "Thumbnail Single MV #{$track->position} berhasil dibuat!",
            ]);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function updateTrack(Request $request, MusicAlbumTrack $track): JsonResponse
    {
        Gate::authorize('update', $track->album);

        /** @var array<string, mixed> $validated */
        $validated = $request->validate([
            'title' => ['sometimes', 'string', 'min:1', 'max:120'],
            'lyrics' => ['nullable', 'string', 'max:5000'],
            'mugen_prompt' => ['nullable', 'string', 'max:2000'],
            'styles' => ['nullable', 'string', 'max:1900'],
            'is_instrumental' => ['sometimes', 'boolean'],
            'selected_music_file_id' => ['nullable', 'integer'],
            'video_clips' => ['nullable', 'array'],
        ]);

        if (array_key_exists('selected_music_file_id', $validated) && $validated['selected_music_file_id'] !== null) {
            $file = MusicFile::query()->with('generation')->find($validated['selected_music_file_id']);
            if ($file === null || $file->generation === null || $file->generation->user_id !== $request->user()->id) {
                return response()->json(['message' => 'Varian audio tidak valid untuk akun Anda.'], 403);
            }
        }

        $track->forceFill($validated)->save();

        return response()->json([
            'album' => $this->serializeAlbum($track->album),
            'message' => "Track #{$track->position} disimpan.",
        ]);
    }

    public function generateTrackMusic(Request $request, MusicAlbumTrack $track): JsonResponse
    {
        Gate::authorize('update', $track->album);

        /** @var User $user */
        $user = $request->user();

        try {
            $mode = ! empty(trim((string) $track->lyrics)) || ! empty(trim((string) $track->styles)) ? 'lyrics' : 'prompt';
            $gen = $this->createGeneration->handle($user, [
                'mode' => $mode,
                'title' => $track->title,
                'prompt' => $track->mugen_prompt ?: "Original track: {$track->title}",
                'lyrics' => $track->lyrics,
                'styles' => $track->styles ?: $track->album->genre.', studio mix',
                'is_instrumental' => $track->is_instrumental,
                'source' => 'album',
            ], null, $track);

            return response()->json([
                'album' => $this->serializeAlbum($track->album),
                'generation_uuid' => $gen->uuid,
                'credit_balance' => $user->fresh()?->credit_balance ?? $user->credit_balance,
                'message' => "Track #{$track->position} ({$track->title}) masuk antrean MuGen.",
            ]);
        } catch (InsufficientCreditsException $e) {
            return response()->json([
                'message' => "Saldo kredit tidak mencukupi (butuh {$e->required}, tersedia {$e->available}).",
            ], 402);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function generateAllTracksMusic(Request $request, MusicAlbum $album): JsonResponse
    {
        Gate::authorize('update', $album);

        /** @var User $user */
        $user = $request->user();
        $album->loadMissing('tracks.selectedMusicFile');

        $queuedCount = 0;
        $skipped = 0;

        foreach ($album->tracks as $track) {
            if ($track->selectedMusicFile !== null || in_array($track->status, ['music_queued', 'music_generating'], true)) {
                $skipped++;
                continue;
            }

            try {
                $mode = ! empty(trim((string) $track->lyrics)) || ! empty(trim((string) $track->styles)) ? 'lyrics' : 'prompt';
                $this->createGeneration->handle($user, [
                    'mode' => $mode,
                    'title' => $track->title,
                    'prompt' => $track->mugen_prompt ?: "Original track: {$track->title}",
                    'lyrics' => $track->lyrics,
                    'styles' => $track->styles ?: $album->genre.', studio mix',
                    'is_instrumental' => $track->is_instrumental,
                    'source' => 'album',
                ], null, $track);
                $queuedCount++;
            } catch (InsufficientCreditsException $e) {
                return response()->json([
                    'album' => $this->serializeAlbum($album),
                    'queued_count' => $queuedCount,
                    'credit_balance' => $user->fresh()?->credit_balance ?? $user->credit_balance,
                    'message' => "{$queuedCount} track berhasil diantrekan, berhenti karena saldo kredit tidak cukup (butuh {$e->required}).",
                ], 402);
            } catch (InvalidArgumentException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
        }

        return response()->json([
            'album' => $this->serializeAlbum($album),
            'queued_count' => $queuedCount,
            'skipped' => $skipped,
            'credit_balance' => $user->fresh()?->credit_balance ?? $user->credit_balance,
            'message' => "{$queuedCount} track dikirim ke antrean MuGen (diproses paralel maks 2 sesuai batas provider).",
        ]);
    }

    public function generateTrackClipImages(Request $request, MusicAlbumTrack $track): JsonResponse
    {
        Gate::authorize('update', $track->album);

        /** @var User $user */
        $user = $request->user();

        try {
            $this->albumPlanner->generateClipImagesForTrack($user, $track->album, $track);

            return response()->json([
                'album' => $this->serializeAlbum($track->album),
                'message' => "Gambar visual Cloudflare AI (Gratis) untuk Track #{$track->position} siap!",
            ]);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function uploadTrackAudio(Request $request, MusicAlbumTrack $track): JsonResponse
    {
        Gate::authorize('update', $track->album);

        $request->validate([
            'audio' => ['required', 'file', 'mimes:mp3,wav,m4a,ogg', 'max:51200'],
            'duration_seconds' => ['nullable', 'integer', 'min:1', 'max:1800'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $file = $request->file('audio');
        $durationSec = $request->integer('duration_seconds') ?: null;

        $asset = $this->assetService->storeUploadedFile(
            user: $user,
            file: $file,
            kind: AssetKind::Audio,
            durationMs: $durationSec ? $durationSec * 1000 : null,
        );

        $gen = MusicGeneration::query()->create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $user->id,
            'album_track_id' => $track->id,
            'mode' => 'prompt',
            'title' => $track->title,
            'source' => 'album',
            'status' => 'completed',
            'progress' => 100,
            'credit_cost' => 0,
            'completed_at' => now(),
        ]);

        $musicFile = MusicFile::query()->create([
            'uuid' => (string) Str::uuid(),
            'music_generation_id' => $gen->id,
            'asset_id' => $asset->id,
            'variant' => 1,
            'mugen_file_id' => 'upload_'.Str::uuid(),
            'size_bytes' => $asset->size_bytes,
            'duration_seconds' => $durationSec,
            'downloaded_at' => now(),
        ]);

        $track->forceFill([
            'selected_music_file_id' => $musicFile->id,
            'status' => 'music_ready',
        ])->save();

        return response()->json([
            'album' => $this->serializeAlbum($track->album),
            'message' => "Audio untuk Track #{$track->position} berhasil diunggah!",
        ]);
    }

    public function uploadTrackShotMedia(Request $request, MusicAlbumTrack $track): JsonResponse
    {
        Gate::authorize('update', $track->album);

        $validated = $request->validate([
            'shot_index' => ['required', 'integer', 'min:0', 'max:19'],
            'file' => ['required', 'file', 'max:204800'],
        ]);

        $uploaded = $request->file('file');
        $mime = (string) ($uploaded->getMimeType() ?: $uploaded->getClientMimeType());
        $isVideo = str_starts_with($mime, 'video/');

        /** @var User $user */
        $user = $request->user();
        $asset = $this->assetService->storeUploadedFile(
            user: $user,
            file: $uploaded,
            kind: $isVideo ? AssetKind::Video : AssetKind::Image,
        );

        $clips = is_array($track->video_clips) ? array_values($track->video_clips) : [];
        $idx = (int) $validated['shot_index'];
        while (count($clips) <= $idx) {
            $clips[] = [
                'position' => count($clips) + 1,
                'visual_prompt' => $track->title,
                'camera_motion' => 'zoom_in',
                'lyric_cue' => '',
                'duration_seconds' => 8,
            ];
        }

        if ($isVideo) {
            $clips[$idx]['video_asset_id'] = $asset->id;
            $clips[$idx]['video_url'] = $this->assetService->signedUrl($asset);
        } else {
            $clips[$idx]['image_asset_id'] = $asset->id;
            $clips[$idx]['image_url'] = $this->assetService->signedUrl($asset);
        }

        $track->forceFill(['video_clips' => $clips])->save();

        return response()->json([
            'album' => $this->serializeAlbum($track->album),
            'message' => ($isVideo ? 'Klip video Flow' : 'Gambar visual').' terpasang di Shot #'.($idx + 1)." Track #{$track->position}.",
        ]);
    }

    public function flowPacket(Request $request, MusicAlbum $album): JsonResponse
    {
        Gate::authorize('view', $album);

        $trackUuid = trim((string) $request->query('track', ''));
        $track = null;
        if ($trackUuid !== '') {
            $track = MusicAlbumTrack::query()
                ->where('music_album_id', $album->id)
                ->where('uuid', $trackUuid)
                ->firstOrFail();
        }

        return response()->json(
            $this->albumPlanner->buildFlowExtensionPacket($album, $track, $request->getSchemeAndHttpHost()),
        );
    }

    public function renderSingleTrack(Request $request, MusicAlbumTrack $track): JsonResponse
    {
        Gate::authorize('update', $track->album);

        /** @var User $user */
        $user = $request->user();

        try {
            $asset = $this->albumRenderer->renderSingleTrackVideo($user, $track->album, $track);

            return response()->json([
                'album' => $this->serializeAlbum($track->album),
                'video_url' => $this->assetService->signedUrl($asset),
                'message' => "Video Klip Track #{$track->position} selesai dirender ke MP4!",
            ]);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function compileAlbum(Request $request, MusicAlbum $album): JsonResponse
    {
        Gate::authorize('update', $album);

        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'shots_per_track' => ['nullable', 'integer', 'min:0', 'max:12'],
        ]);
        if (isset($validated['shots_per_track'])) {
            $album->forceFill(['shots_per_track' => (int) $validated['shots_per_track']])->save();
        }

        try {
            $updated = $this->albumRenderer->compileAlbum($user, $album);

            return response()->json([
                'album' => $this->serializeAlbum($updated),
                'message' => 'Album penuh MP4 & daftar Chapter YouTube berhasil dikompilasi!',
            ]);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function destroy(MusicAlbum $album): JsonResponse
    {
        Gate::authorize('delete', $album);
        $album->delete();

        return response()->json(['message' => 'Album berhasil dihapus.']);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeAlbum(MusicAlbum $album): array
    {
        $album->load([
            'compiledAsset',
            'thumbnailAsset',
            'tracks.selectedMusicFile.asset',
            'tracks.renderedClipAsset',
            'tracks.thumbnailAsset',
            'tracks.generations.files.asset',
        ]);

        return [
            'uuid' => $album->uuid,
            'title' => $album->title,
            'theme_idea' => $album->theme_idea,
            'genre' => $album->genre,
            'language_code' => $album->language_code,
            'aspect_ratio' => $album->aspect_ratio,
            'track_count' => $album->track_count,
            'shots_per_track' => (int) ($album->shots_per_track ?? 4),
            'visual_style_id' => $album->visual_style_id,
            'character_dna' => $album->character_dna,
            'character_lock_summary' => $album->character_lock_summary,
            'status' => $album->status,
            'error_message' => $album->error_message,
            'compiled_url' => $album->compiledAsset ? $this->assetService->signedUrl($album->compiledAsset) : null,
            'compiled_chapters' => $album->compiled_chapters ?? [],
            'seo_package' => $album->seo_package,
            'thumbnail_url' => $album->thumbnailAsset ? $this->assetService->signedUrl($album->thumbnailAsset) : null,
            'tracks' => $album->tracks->map(function (MusicAlbumTrack $t): array {
                $firstVisualAssetUuid = null;
                $clips = is_array($t->video_clips) ? $t->video_clips : [];
                $normalizedClips = array_map(function (array $c) use (&$firstVisualAssetUuid): array {
                    $imgUrl = $c['image_url'] ?? null;
                    if (! empty($c['image_asset_id'])) {
                        $ia = Asset::query()->find((int) $c['image_asset_id']);
                        if ($ia !== null) {
                            $imgUrl = $this->assetService->signedUrl($ia);
                            $firstVisualAssetUuid ??= $ia->uuid;
                        }
                    }
                    $vidUrl = $c['video_url'] ?? null;
                    if (! empty($c['video_asset_id'])) {
                        $va = Asset::query()->find((int) $c['video_asset_id']);
                        if ($va !== null) {
                            $vidUrl = $this->assetService->signedUrl($va);
                            $firstVisualAssetUuid = $va->uuid;
                        }
                    }

                    return array_merge($c, [
                        'image_url' => $imgUrl,
                        'video_url' => $vidUrl,
                    ]);
                }, $clips);

                return [
                    'id' => $t->id,
                    'uuid' => $t->uuid,
                    'position' => $t->position,
                    'title' => $t->title,
                    'lyrics' => $t->lyrics,
                    'mugen_prompt' => $t->mugen_prompt,
                    'styles' => $t->styles,
                    'is_instrumental' => $t->is_instrumental,
                    'status' => $t->status,
                    'selected_music_file_id' => $t->selected_music_file_id,
                    'selected_audio_url' => $t->selectedMusicFile?->asset
                        ? $this->assetService->signedUrl($t->selectedMusicFile->asset)
                        : null,
                    'selected_audio_asset_uuid' => $t->selectedMusicFile?->asset?->uuid,
                    'first_visual_asset_uuid' => $firstVisualAssetUuid,
                    'rendered_mv_url' => $t->renderedClipAsset
                        ? $this->assetService->signedUrl($t->renderedClipAsset)
                        : null,
                    'seo_package' => $t->seo_package,
                    'thumbnail_url' => $t->thumbnailAsset
                        ? $this->assetService->signedUrl($t->thumbnailAsset)
                        : null,
                    'video_clips' => $normalizedClips,
                    'generations' => $t->generations->map(fn (MusicGeneration $g): array => [
                        'uuid' => $g->uuid,
                        'status' => $g->status,
                        'progress' => $g->progress,
                        'error_message' => $g->error_message,
                        'files' => $g->files->map(fn (MusicFile $f): array => [
                            'id' => $f->id,
                            'uuid' => $f->uuid,
                            'variant' => $f->variant,
                            'duration_seconds' => $f->duration_seconds,
                            'url' => $f->asset ? $this->assetService->signedUrl($f->asset) : null,
                        ])->values()->all(),
                    ])->values()->all(),
                ];
            })->values()->all(),
        ];
    }
}
