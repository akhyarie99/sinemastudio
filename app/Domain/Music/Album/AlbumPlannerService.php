<?php

declare(strict_types=1);

namespace App\Domain\Music\Album;

use App\Enums\ApiKeyProvider;
use App\Enums\AssetKind;
use App\Enums\AssetSource;
use App\Models\Asset;
use App\Models\Language;
use App\Models\MusicAlbum;
use App\Models\MusicAlbumTrack;
use App\Models\Project;
use App\Models\User;
use App\Models\UserApiKey;
use App\Models\VisualStyle;
use App\Providers\Ai\Contracts\ImageProvider;
use App\Providers\Ai\Contracts\TextProvider;
use App\Services\Keys\KeyPool;
use App\Services\Studio\AssetService;
use App\Services\Studio\CharacterDnaService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AlbumPlannerService
{
    public function __construct(
        private readonly KeyPool $keyPool,
        private readonly TextProvider $textProvider,
        private readonly ImageProvider $imageProvider,
        private readonly AssetService $assetService,
        private readonly CharacterDnaService $characterDnaService,
    ) {
    }

    /**
     * Generate complete Tracklist + Lyrics + MuGen Styles/Prompts + 4-Shot Video Clip Prompts with Character DNA Lock.
     */
    public function generatePlan(User $user, MusicAlbum $album): MusicAlbum
    {
        $trackCount = max(2, min(30, (int) $album->track_count));
        $shotsPerTrack = $album->shots_per_track === 0 ? 0 : max(4, min(12, (int) ($album->shots_per_track ?? 4)));
        $lang = Language::query()->where('code', $album->language_code)->first();
        $langName = $lang !== null ? $lang->name : 'Bahasa Indonesia';

        $visualStyle = $album->visual_style_id
            ? VisualStyle::query()->where('slug', $album->visual_style_id)->orWhere('id', $album->visual_style_id)->first()
            : null;
        $styleName = $visualStyle?->name ?? 'Cinematic Realistic';
        $styleSuffix = $visualStyle?->prompt_suffix ?? 'cinematic film lighting, high detail, 8k';

        $existingDna = is_array($album->character_dna) ? $album->character_dna : [];
        $lockBlock = $this->characterDnaService->buildLockBlock($existingDna);

        $usedTrackTitles = MusicAlbumTrack::query()
            ->where('music_album_id', '!=', $album->id)
            ->whereHas('album', fn ($q) => $q->where('user_id', $user->id))
            ->latest('id')
            ->limit(100)
            ->pluck('title')
            ->map(fn (string $t): string => trim($t))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $system = $shotsPerTrack === 0
            ? 'Kamu adalah Music Producer & Playlist Curator profesional. '
                ."Tugasmu menyusun {$trackCount} lagu/track playlist relaksasi atau musik berurutan dari satu ide besar "
                .'untuk kebutuhan musik latar / Looping Studio 1–10 jam. '
                .'Sertakan lirik (jika bukan instrumental) serta prompt & tag gaya bahasa Inggris yang kaya variasi instrumen untuk generator musik AI (MuGen/Suno style). '
                ."Bahasa utama: {$langName}. "
                .'Pastikan setiap lagu memiliki progression mood yang halus dan menenangkan dari Track 1 sampai Track terakhir, '
                .'judul track dan nuansa aransemen tidak mengulang album sebelumnya, '
                .'dan JANGAN menyebut nama artis asli berhak cipta dalam tag gaya maupun prompt.'
            : 'Kamu adalah Music Producer & Music Video Director profesional. '
                ."Tugasmu menyusun 1 Album Musik Lengkap ({$trackCount} lagu/track berurutan) dari satu ide besar, "
                .'termasuk lirik lagu siap nyanyi, prompt & tag gaya bahasa Inggris untuk generator musik AI (MuGen/Suno style), '
                ."serta {$shotsPerTrack} shot prompt video klip sinematik per track dengan kesinambungan karakter yang konsisten di seluruh album. "
                ."Bahasa lirik utama: {$langName}. Gaya visual video klip: {$styleName} ({$styleSuffix}). "
                .'Pastikan setiap lagu memiliki progression emosi yang saling melengkapi dari Track 1 sampai Track terakhir, '
                .'judul track dan nuansa aransemen tidak mengulang album sebelumnya, '
                .'dan JANGAN menyebut nama artis asli berhak cipta dalam tag gaya maupun prompt.';

        $userPrompt = implode("\n", array_filter([
            "Judul Album: {$album->title}",
            "Ide / Tema Besar Album: {$album->theme_idea}",
            "Genre Utama: {$album->genre}",
            "Jumlah Track: {$trackCount} lagu",
            $shotsPerTrack === 0
                ? 'Mode: Khusus Audio Playlist / Studio Looping (TIDAK perlu membuat shot adegan video klip).'
                : "Jumlah Shot Video Klip per Track: {$shotsPerTrack} adegan berurutan",
            $shotsPerTrack > 0 ? "Rasio Video Klip: {$album->aspect_ratio}" : null,
            $shotsPerTrack > 0
                ? ($lockBlock !== '' ? "Karakter Utama Wajib Konsisten:\n{$lockBlock}" : 'Tentukan juga profil visual karakter/tokoh utama video klip yang konsisten di seluruh album.')
                : null,
            $usedTrackTitles !== []
                ? 'DAFTAR JUDUL LAGU YANG SUDAH PERNAH DIPAKAI DI ALBUM LAIN (WAJIB HINDARI — dilarang memakai judul atau konsep yang sama/mirip, ciptakan 100% judul lagu, lirik, dan suasana adegan baru): '.implode(', ', array_slice($usedTrackTitles, 0, 80))
                : null,
        ]));

        $trackProperties = [
            'position' => ['type' => 'integer'],
            'title' => ['type' => 'string'],
            'styles' => ['type' => 'string'],
            'mugen_prompt' => ['type' => 'string'],
            'lyrics' => ['type' => 'string'],
            'is_instrumental' => ['type' => 'boolean'],
        ];
        $trackRequired = ['position', 'title', 'styles', 'mugen_prompt', 'lyrics', 'is_instrumental'];
        if ($shotsPerTrack > 0) {
            $trackRequired[] = 'shots';
            $trackProperties['shots'] = [
                'type' => 'array',
                'minItems' => $shotsPerTrack,
                'maxItems' => $shotsPerTrack,
                'items' => [
                    'type' => 'object',
                    'required' => ['position', 'visual_prompt', 'camera_motion', 'lyric_cue', 'duration_seconds'],
                    'properties' => [
                        'position' => ['type' => 'integer'],
                        'visual_prompt' => ['type' => 'string'],
                        'camera_motion' => ['type' => 'string'],
                        'lyric_cue' => ['type' => 'string'],
                        'duration_seconds' => ['type' => 'integer'],
                    ],
                ],
            ];
        }

        $schema = [
            'type' => 'object',
            'required' => ['character_visual_summary', 'tracks'],
            'properties' => [
                'character_name' => ['type' => 'string'],
                'character_visual_summary' => ['type' => 'string'],
                'tracks' => [
                    'type' => 'array',
                    'minItems' => $trackCount,
                    'maxItems' => $trackCount,
                    'items' => [
                        'type' => 'object',
                        'required' => $trackRequired,
                        'properties' => $trackProperties,
                    ],
                ],
            ],
        ];

        $result = $this->keyPool->runWithRotation(
            $user,
            ApiKeyProvider::Gemini,
            fn (UserApiKey $key): array => $this->textProvider->generateJson($system, $userPrompt, $schema, $key),
        );

        $resolvedDna = $existingDna;
        if ($lockBlock === '') {
            $charName = trim((string) ($result['character_name'] ?? 'Tokoh Utama'));
            $charSummary = trim((string) ($result['character_visual_summary'] ?? ''));
            if ($charName !== '' || $charSummary !== '') {
                $resolvedDna = [
                    'name' => $charName !== '' ? $charName : 'Tokoh Utama',
                    'age_gender' => '',
                    'face_hair' => $charSummary,
                    'posture' => '',
                    'clothing' => '',
                    'details' => '',
                ];
                $lockBlock = $this->characterDnaService->buildLockBlock($resolvedDna);
            }
        }

        $rawTracks = is_array($result['tracks'] ?? null) ? array_values($result['tracks']) : [];
        $forbiddenLower = array_map('mb_strtolower', $usedTrackTitles);
        foreach ($rawTracks as $idx => &$tRow) {
            if (! is_array($tRow)) {
                continue;
            }
            $cand = trim((string) ($tRow['title'] ?? ''));
            if ($cand === '') {
                $cand = 'Track #'.($idx + 1);
            }
            $lower = mb_strtolower($cand);
            if (in_array($lower, $forbiddenLower, true)) {
                $suffixes = ['Nocturne', 'Chapter II', 'Moonlight Mix', 'Horizon', 'Solitude', 'Twilight'];
                $pick = $suffixes[$idx % count($suffixes)];
                $cand = "{$cand} ({$pick})";
                $lower = mb_strtolower($cand);
            }
            $forbiddenLower[] = $lower;
            $tRow['title'] = $cand;
        }
        unset($tRow);

        $allowedCameras = ['zoom_in', 'zoom_out', 'pan_left', 'pan_right', 'tilt_up', 'static'];

        DB::transaction(function () use ($album, $trackCount, $shotsPerTrack, $rawTracks, $resolvedDna, $lockBlock, $styleName, $allowedCameras): void {
            $album->forceFill([
                'character_dna' => $resolvedDna !== [] ? $resolvedDna : $album->character_dna,
                'character_lock_summary' => $lockBlock !== '' ? $lockBlock : trim((string) ($album->theme_idea)),
                'tracks_outline' => $rawTracks,
                'status' => 'ready',
                'error_message' => null,
            ])->save();

            for ($i = 0; $i < $trackCount; $i++) {
                $pos = $i + 1;
                $item = is_array($rawTracks[$i] ?? null) ? $rawTracks[$i] : [];

                $rawShots = is_array($item['shots'] ?? null) ? array_values($item['shots']) : [];
                $shots = [];
                for ($s = 0; $s < $shotsPerTrack; $s++) {
                    $sPos = $s + 1;
                    $shotItem = is_array($rawShots[$s] ?? null) ? $rawShots[$s] : [];
                    $cam = trim((string) ($shotItem['camera_motion'] ?? 'zoom_in'));
                    if (! in_array($cam, $allowedCameras, true)) {
                        $cam = $allowedCameras[($s + $i) % count($allowedCameras)];
                    }
                    $rawPrompt = trim((string) ($shotItem['visual_prompt'] ?? ''))
                        ?: "Cinematic music video scene {$sPos} for track {$pos}: {$album->theme_idea}";

                    $lockedPrompt = $lockBlock !== '' && ! str_contains($rawPrompt, '[CHARACTER LOCK:')
                        ? "{$lockBlock} {$rawPrompt}. Style: {$styleName}."
                        : "{$rawPrompt}. Style: {$styleName}.";

                    $shots[] = [
                        'position' => $sPos,
                        'visual_prompt' => $lockedPrompt,
                        'camera_motion' => $cam,
                        'lyric_cue' => trim((string) ($shotItem['lyric_cue'] ?? '')),
                        'duration_seconds' => max(5, min(15, (int) ($shotItem['duration_seconds'] ?? 8))),
                        'image_asset_id' => null,
                        'image_url' => null,
                        'video_asset_id' => null,
                        'video_url' => null,
                    ];
                }

                $existingTrack = MusicAlbumTrack::query()
                    ->where('music_album_id', $album->id)
                    ->where('position', $pos)
                    ->first();

                $attrs = [
                    'title' => mb_substr(trim((string) ($item['title'] ?? '')) ?: "Track {$pos} — {$album->title}", 0, 110),
                    'styles' => mb_substr(trim((string) ($item['styles'] ?? '')) ?: "{$album->genre}, emotional melody, clean studio mix", 0, 1800),
                    'mugen_prompt' => mb_substr(trim((string) ($item['mugen_prompt'] ?? '')) ?: "Original {$album->genre} song about {$album->theme_idea}, track {$pos}", 0, 1900),
                    'lyrics' => mb_substr(trim((string) ($item['lyrics'] ?? '')), 0, 4800),
                    'is_instrumental' => (bool) ($item['is_instrumental'] ?? false),
                    'video_clips' => $shots,
                ];

                if ($existingTrack !== null) {
                    // Preserve already uploaded visual assets per shot when re-planning if positions match
                    $oldShots = is_array($existingTrack->video_clips) ? $existingTrack->video_clips : [];
                    foreach ($shots as $idx => &$newShot) {
                        if (is_array($oldShots[$idx] ?? null)) {
                            $newShot['image_asset_id'] = $oldShots[$idx]['image_asset_id'] ?? null;
                            $newShot['image_url'] = $oldShots[$idx]['image_url'] ?? null;
                            $newShot['video_asset_id'] = $oldShots[$idx]['video_asset_id'] ?? null;
                            $newShot['video_url'] = $oldShots[$idx]['video_url'] ?? null;
                        }
                    }
                    unset($newShot);
                    $attrs['video_clips'] = $shots;
                    $existingTrack->forceFill($attrs)->save();
                } else {
                    MusicAlbumTrack::query()->create(array_merge($attrs, [
                        'uuid' => (string) Str::uuid(),
                        'music_album_id' => $album->id,
                        'position' => $pos,
                        'status' => 'planned',
                    ]));
                }
            }

            MusicAlbumTrack::query()
                ->where('music_album_id', $album->id)
                ->where('position', '>', $trackCount)
                ->delete();
        });

        return $album->fresh(['tracks.selectedMusicFile.asset', 'tracks.renderedClipAsset', 'compiledAsset']);
    }

    /**
     * Generate free Cloudflare Workers AI images for all shots in a track (0 credits!).
     *
     * @return list<array<string, mixed>>
     */
    public function generateClipImagesForTrack(User $user, MusicAlbum $album, MusicAlbumTrack $track): array
    {
        $shots = is_array($track->video_clips) ? array_values($track->video_clips) : [];
        if ($shots === []) {
            $shots = [[
                'position' => 1,
                'visual_prompt' => "{$album->character_lock_summary} Cinematic music video scene for {$track->title}",
                'camera_motion' => 'zoom_in',
                'lyric_cue' => $track->title,
                'duration_seconds' => 8,
            ]];
        }

        $aspect = $album->aspect_ratio ?: '16:9';

        foreach ($shots as $idx => &$shot) {
            if (! is_array($shot)) {
                continue;
            }
            if (! empty($shot['image_asset_id'])) {
                continue;
            }

            $promptEn = trim((string) ($shot['visual_prompt'] ?? "Cinematic music video frame for {$track->title}"));
            $imgResult = $this->keyPool->runWithRotation(
                $user,
                ApiKeyProvider::Cloudflare,
                fn (UserApiKey $key) => $this->imageProvider->generate($promptEn, $aspect, null, $key),
            );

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
                    'album_uuid' => $album->uuid,
                    'track_uuid' => $track->uuid,
                    'shot_position' => $idx + 1,
                ],
            );

            $shot['image_asset_id'] = $asset->id;
            $shot['image_url'] = $this->assetService->signedUrl($asset);
        }
        unset($shot);

        $track->forceFill(['video_clips' => $shots])->save();

        return $shots;
    }

    /**
     * Build JSON packet compatible with Sinema Flow Companion Chrome Extension (for a single track or full album).
     *
     * @return array<string, mixed>
     */
    public function buildFlowExtensionPacket(MusicAlbum $album, ?MusicAlbumTrack $track = null, string $studioOrigin = ''): array
    {
        $album->loadMissing('tracks');
        $tracks = $track !== null ? collect([$track]) : $album->tracks;

        $lockText = trim((string) ($album->character_lock_summary ?: $this->characterDnaService->buildLockBlock($album->character_dna ?? [])));
        if ($lockText === '') {
            $lockText = "Consistent main character and cinematic color palette for album: {$album->title}";
        }

        $shotsPayload = [];
        $counter = 1;

        foreach ($tracks as $t) {
            $clips = is_array($t->video_clips) ? $t->video_clips : [];
            if ($clips === []) {
                $clips = [[
                    'position' => 1,
                    'visual_prompt' => "{$lockText} Cinematic music video scene for {$t->title}",
                    'camera_motion' => 'zoom_in',
                    'lyric_cue' => $t->title,
                    'duration_seconds' => 8,
                ]];
            }

            foreach ($clips as $clip) {
                $pad = str_pad((string) $counter, 2, '0', STR_PAD_LEFT);
                $imgUrl = null;
                if (! empty($clip['image_asset_id'])) {
                    $imgAsset = Asset::query()->find((int) $clip['image_asset_id']);
                    if ($imgAsset !== null) {
                        $imgUrl = $this->assetService->signedUrl($imgAsset);
                    }
                }
                $vidUrl = null;
                if (! empty($clip['video_asset_id'])) {
                    $vidAsset = Asset::query()->find((int) $clip['video_asset_id']);
                    if ($vidAsset !== null) {
                        $vidUrl = $this->assetService->signedUrl($vidAsset);
                    }
                }

                $camera = (string) ($clip['camera_motion'] ?? 'zoom_in');
                $basePrompt = trim((string) ($clip['visual_prompt'] ?? ''));
                $flowPrompt = str_contains($basePrompt, '[CHARACTER LOCK:')
                    ? "{$basePrompt} Camera motion: {$camera}. Maintain identical character appearance, face, outfit, and lighting."
                    : "{$lockText} {$basePrompt}. Camera motion: {$camera}. Maintain identical character appearance, face, outfit, and lighting.";

                $shotsPayload[] = [
                    'index' => $counter,
                    'shot_id' => $counter,
                    'scene_id' => $t->id,
                    'filename' => "track_{$t->position}_shot_{$pad}.mp4",
                    'image_filename' => "track_{$t->position}_shot_{$pad}.png",
                    'speaker' => "Track {$t->position}",
                    'speaker_name' => $t->title,
                    'emotion' => $album->genre,
                    'camera_angle' => $camera,
                    'duration_ms' => max(4000, ((int) ($clip['duration_seconds'] ?? 8)) * 1000),
                    'image_url' => $imgUrl,
                    'video_url' => $vidUrl,
                    'flow_prompt' => $flowPrompt,
                    'text' => (string) ($clip['lyric_cue'] ?: $t->title),
                ];
                $counter++;
            }
        }

        return [
            'schema_version' => 1,
            'project_type' => 'music_album',
            'project_uuid' => $track !== null ? $track->uuid : $album->uuid,
            'title' => $track !== null ? "Track {$track->position} — {$track->title}" : $album->title,
            'series_title' => $album->title,
            'aspect_ratio' => $album->aspect_ratio ?: '16:9',
            'studio_origin' => $studioOrigin,
            'character_lock' => [
                'host' => $lockText,
                'studio' => "{$album->genre} — {$album->theme_idea}",
            ],
            'master_images' => [
                'host_ref_url' => null,
            ],
            'shots' => $shotsPayload,
        ];
    }

    /**
     * Suggest an instrumental MuGen music brief based on a Video AI / Motion / Podcast project script.
     *
     * @return array{title: string, mode: string, prompt: string, styles: string, is_instrumental: bool}
     */
    public function suggestMusicBriefForProject(User $user, Project $project): array
    {
        $project->loadMissing('scenes');
        $excerpt = $project->scenes->take(4)->map(fn ($s): string => trim((string) $s->narration))->filter()->implode(' ');
        $excerpt = mb_substr($excerpt, 0, 700);

        try {
            $system = 'Kamu adalah Music Supervisor film & kreator video. '
                .'Dari judul, topik, dan cuplikan naskah narasi video, buat 1 rekomendasi musik latar INSTRUMENTAL (tanpa vokal agar tidak bertabrakan dengan voice over) '
                .'untuk generator musik AI MuGen. Semua tag `styles` dalam bahasa Inggris ringkas, tanpa menyebut nama artis.';

            $userPrompt = "Judul Proyek: {$project->title}\nTopik: {$project->topic}\nCuplikan Naskah: {$excerpt}";
            $schema = [
                'type' => 'object',
                'required' => ['title', 'prompt', 'styles'],
                'properties' => [
                    'title' => ['type' => 'string'],
                    'prompt' => ['type' => 'string'],
                    'styles' => ['type' => 'string'],
                ],
            ];

            $res = $this->keyPool->runWithRotation(
                $user,
                ApiKeyProvider::Gemini,
                fn (UserApiKey $key): array => $this->textProvider->generateJson($system, $userPrompt, $schema, $key),
            );

            return [
                'title' => mb_substr(trim((string) ($res['title'] ?? "BGM {$project->title}")), 0, 95),
                'mode' => 'prompt',
                'prompt' => mb_substr(trim((string) ($res['prompt'] ?? '')), 0, 1800),
                'styles' => mb_substr(trim((string) ($res['styles'] ?? 'cinematic ambient background score, soft piano, subtle strings')), 0, 1800),
                'is_instrumental' => true,
            ];
        } catch (\Throwable) {
            return [
                'title' => mb_substr("BGM — {$project->title}", 0, 95),
                'mode' => 'prompt',
                'prompt' => mb_substr("Atmospheric instrumental background music matching theme: {$project->title}. {$project->topic}", 0, 1800),
                'styles' => 'cinematic ambient background score, gentle piano, subtle warm strings, steady mood, no vocals',
                'is_instrumental' => true,
            ];
        }
    }

    public function generateAlbumSeo(User $user, MusicAlbum $album): MusicAlbum
    {
        $album->loadMissing('tracks');
        $lang = Language::query()->where('code', $album->language_code)->first();
        $langName = $lang !== null ? $lang->name : 'Bahasa Indonesia';
        $trackLines = $album->tracks
            ->map(fn (MusicAlbumTrack $t): string => "{$t->position}. {$t->title} ({$t->styles})")
            ->implode("\n");

        $context = implode("\n", array_filter([
            "Jenis: Full Music Album Compilation ({$album->tracks->count()} tracks)",
            "Judul Album: {$album->title}",
            "Genre / Mood: {$album->genre}",
            "Bahasa Target Penonton: {$langName}",
            "Konsep / Cerita Album: {$album->theme_idea}",
            $trackLines !== '' ? "Daftar Track:\n{$trackLines}" : null,
            $album->character_lock_summary ? "Konsep Visual Utama: {$album->character_lock_summary}" : null,
        ]));

        $seo = $this->generateYoutubeSeoJson(
            $user,
            "Full Album: {$album->title}",
            $context,
            $album->aspect_ratio ?: '16:9',
            $langName,
        );

        $album->forceFill(['seo_package' => $seo])->save();

        return $album->fresh(['compiledAsset', 'thumbnailAsset', 'tracks']) ?? $album;
    }

    public function generateTrackSeo(User $user, MusicAlbum $album, MusicAlbumTrack $track): MusicAlbumTrack
    {
        $lang = Language::query()->where('code', $album->language_code)->first();
        $langName = $lang !== null ? $lang->name : 'Bahasa Indonesia';
        $firstShot = is_array($track->video_clips[0] ?? null) ? ($track->video_clips[0]['visual_prompt'] ?? '') : '';

        $context = implode("\n", array_filter([
            "Jenis: Single Music Video Track (#{$track->position} dari Album {$album->title})",
            "Judul Lagu: {$track->title}",
            "Genre / Tag MuGen: {$track->styles}",
            "Bahasa Target Penonton: {$langName}",
            $track->mugen_prompt ? "Konsep Lagu: {$track->mugen_prompt}" : null,
            $track->lyrics ? 'Cuplikan Lirik: '.mb_substr($track->lyrics, 0, 350) : null,
            $firstShot !== '' ? "Konsep Visual Shot: {$firstShot}" : null,
        ]));

        $seo = $this->generateYoutubeSeoJson(
            $user,
            "Single MV: {$track->title}",
            $context,
            $album->aspect_ratio ?: '16:9',
            $langName,
        );

        $track->forceFill(['seo_package' => $seo])->save();

        return $track->fresh(['thumbnailAsset']) ?? $track;
    }

    public function generateAlbumThumbnail(User $user, MusicAlbum $album, ?string $customPrompt = null): Asset
    {
        $seoPrompt = is_array($album->seo_package ?? null) ? trim((string) ($album->seo_package['thumbnail_prompt'] ?? '')) : '';
        $prompt = trim((string) ($customPrompt ?? ''))
            ?: $seoPrompt
            ?: implode('. ', array_filter([
                trim((string) ($album->character_lock_summary ?? '')),
                "High-contrast cinematic YouTube music album cover illustration for '{$album->title}' ({$album->genre})",
                trim((string) $album->theme_idea),
                'Rich atmospheric lighting, focal composition with clear visual space, ultra detailed 8k digital artwork, no text, no watermarks',
            ]));

        $asset = $this->renderCoverAsset($user, $prompt, $album->aspect_ratio ?: '16:9', [
            'album_uuid' => $album->uuid,
            'role' => 'album_thumbnail',
        ]);

        $album->forceFill(['thumbnail_asset_id' => $asset->id])->save();

        return $asset;
    }

    public function generateTrackThumbnail(User $user, MusicAlbum $album, MusicAlbumTrack $track, ?string $customPrompt = null): Asset
    {
        $seoPrompt = is_array($track->seo_package ?? null) ? trim((string) ($track->seo_package['thumbnail_prompt'] ?? '')) : '';
        $firstShot = is_array($track->video_clips[0] ?? null) ? trim((string) ($track->video_clips[0]['visual_prompt'] ?? '')) : '';

        $prompt = trim((string) ($customPrompt ?? ''))
            ?: $seoPrompt
            ?: implode('. ', array_filter([
                $firstShot ?: trim((string) ($album->character_lock_summary ?? '')),
                "Cinematic YouTube music video thumbnail artwork for song '{$track->title}' ({$track->styles})",
                'Dramatic moody lighting, ultra sharp 8k visual cover art, no text, no logos',
            ]));

        $asset = $this->renderCoverAsset($user, $prompt, $album->aspect_ratio ?: '16:9', [
            'album_uuid' => $album->uuid,
            'track_uuid' => $track->uuid,
            'role' => 'track_thumbnail',
        ]);

        $track->forceFill(['thumbnail_asset_id' => $asset->id])->save();

        return $asset;
    }

    /**
     * @return array{titles: list<string>, description: string, tags: list<string>, hashtags: list<string>, thumbnail_prompt: string}
     */
    private function generateYoutubeSeoJson(
        User $user,
        string $subject,
        string $context,
        string $aspect,
        string $langName,
    ): array {
        $system = "Kamu adalah pakar SEO YouTube & Music Marketing untuk channel musik/relaksasi/cerita lagu. Bahasa output judul, deskripsi, dan sebagian tag harus sesuai {$langName} (campur istilah pencarian musik global berbahasa Inggris bila relevan agar jangkauan luas). Buat: "
            .'1) `titles`: 3 judul YouTube menarik & clickable (maks 80 karakter per judul); '
            .'2) `description`: deskripsi YouTube natural ~100–140 kata lengkap dengan ajakan like, komentar, & subscribe; '
            .'3) `tags`: 12–16 keyword tag pencarian YouTube (frasa ringkas tanpa tanda #); '
            .'4) `hashtags`: 6–8 hashtag diawali tanda #; '
            .'5) `thumbnail_prompt`: 1 prompt visual berbahasa Inggris yang detail & estetik untuk gambar cover thumbnail (tanpa tulisan/teks di gambar, no text, high contrast).';

        $schema = [
            'type' => 'object',
            'required' => ['titles', 'description', 'tags', 'hashtags', 'thumbnail_prompt'],
            'properties' => [
                'titles' => ['type' => 'array', 'minItems' => 3, 'maxItems' => 3, 'items' => ['type' => 'string']],
                'description' => ['type' => 'string'],
                'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
                'hashtags' => ['type' => 'array', 'items' => ['type' => 'string']],
                'thumbnail_prompt' => ['type' => 'string'],
            ],
        ];

        $res = $this->keyPool->runWithRotation(
            $user,
            ApiKeyProvider::Gemini,
            fn (UserApiKey $key): array => $this->textProvider->generateJson(
                $system,
                "Target: {$subject}\nRasio Video: {$aspect}\n\n{$context}",
                $schema,
                $key,
            ),
        );

        $titles = array_values(array_filter(array_map(
            fn ($v): string => mb_substr(trim((string) $v), 0, 100),
            is_array($res['titles'] ?? null) ? $res['titles'] : [],
        )));
        $tags = array_values(array_filter(array_map(
            fn ($v): string => ltrim(trim((string) $v), '#'),
            is_array($res['tags'] ?? null) ? $res['tags'] : [],
        )));
        $hashtags = array_values(array_filter(array_map(function ($v): string {
            $clean = preg_replace('/\s+/', '', trim((string) $v)) ?? '';

            return $clean === '' ? '' : (str_starts_with($clean, '#') ? $clean : "#{$clean}");
        }, is_array($res['hashtags'] ?? null) ? $res['hashtags'] : [])));

        return [
            'titles' => $titles !== [] ? array_slice($titles, 0, 3) : [$subject],
            'description' => trim((string) ($res['description'] ?? $context)),
            'tags' => array_slice($tags, 0, 18),
            'hashtags' => array_slice($hashtags, 0, 10),
            'thumbnail_prompt' => trim((string) ($res['thumbnail_prompt'] ?? "Cinematic YouTube album cover artwork for {$subject}, atmospheric lighting, 8k, no text")),
        ];
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function renderCoverAsset(User $user, string $prompt, string $aspect, array $meta): Asset
    {
        $imgResult = $this->keyPool->runWithRotation(
            $user,
            ApiKeyProvider::Cloudflare,
            fn (UserApiKey $key) => $this->imageProvider->generate($prompt, $aspect, null, $key),
        );

        return $this->assetService->storeBytes(
            user: $user,
            bytes: $imgResult->bytes,
            kind: AssetKind::Image,
            source: AssetSource::Cloudflare,
            mime: $imgResult->mime,
            extension: $imgResult->extension,
            width: $imgResult->width,
            height: $imgResult->height,
            meta: $meta,
        );
    }
}
