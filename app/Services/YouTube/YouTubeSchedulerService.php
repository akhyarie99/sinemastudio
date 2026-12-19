<?php

declare(strict_types=1);

namespace App\Services\YouTube;

use App\Domain\Music\Album\AlbumPlannerService;
use App\Enums\ApiKeyProvider;
use App\Enums\AssetKind;
use App\Enums\AssetSource;
use App\Models\Asset;
use App\Models\ContentScheduleItem;
use App\Models\MusicAlbum;
use App\Models\MusicAlbumTrack;
use App\Models\MusicLoopJob;
use App\Models\Project;
use App\Models\User;
use App\Models\UserApiKey;
use App\Models\YoutubeChannel;
use App\Models\YoutubePublishJob;
use App\Providers\Ai\Contracts\TextProvider;
use App\Services\Keys\KeyPool;
use App\Services\Storage\DriveArchiveService;
use App\Services\Studio\AssetService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

final class YouTubeSchedulerService
{
    public function __construct(
        private readonly AssetService $assetService,
        private readonly DriveArchiveService $driveArchive,
        private readonly AlbumPlannerService $albumPlanner,
        private readonly KeyPool $keyPool,
        private readonly TextProvider $textProvider,
    ) {
    }

    public function enqueueFromAutopilotItem(ContentScheduleItem $item): ?YoutubePublishJob
    {
        $item->loadMissing(['schedule.youtubeChannel', 'project.scenes.shots.imageAsset', 'outputAsset', 'user']);
        $schedule = $item->schedule;
        $channel = $schedule?->youtubeChannel;

        if ($schedule === null || $channel === null || ! $schedule->youtube_auto_publish) {
            return null;
        }

        $videoAsset = $item->outputAsset;
        if ($videoAsset === null || ! str_starts_with(strtolower((string) $videoAsset->mime), 'video/')) {
            return null;
        }

        $existing = YoutubePublishJob::query()
            ->where('source_type', 'autopilot_item')
            ->where('source_id', $item->id)
            ->whereIn('status', ['queued', 'uploading', 'completed'])
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $project = $item->project;
        $seo = is_array($project?->seo) ? $project->seo : [];
        $title = $this->pickSeoTitle($seo, $project?->title ?: $item->topic);
        $description = $this->buildSeoDescription($seo, $item->topic);
        $tags = $this->pickSeoTags($seo);

        $thumbAsset = $this->resolveProjectThumbnailAsset($item->user, $project, $videoAsset);

        $jitter = max(0, min(120, (int) ($schedule->youtube_jitter_minutes ?? 25)));
        $publishAt = $this->computeSafePublishSlot(
            baseTime: $item->scheduled_for ?: now(),
            jitterMinutes: $jitter,
            channel: $channel,
        );

        return YoutubePublishJob::query()->create([
            'user_id' => $item->user_id,
            'youtube_channel_id' => $channel->id,
            'source_type' => 'autopilot_item',
            'source_id' => $item->id,
            'video_asset_id' => $videoAsset->id,
            'thumbnail_asset_id' => $thumbAsset?->id,
            'playlist_title' => $schedule->title ?: null,
            'title' => Str::limit($title, 100, ''),
            'description' => $description,
            'tags' => $tags,
            'category_id' => $schedule->youtube_category_id ?: $channel->default_category_id ?: '24',
            'default_language' => $item->language_code ?: 'id',
            'privacy_status' => $schedule->youtube_privacy ?: $channel->default_privacy ?: 'private',
            'publish_at' => $publishAt,
            'upload_trigger_at' => $this->resolveUploadTriggerAt($publishAt),
            'status' => 'queued',
            'progress' => 0,
        ]);
    }

    public function enqueueAutopilotItemManual(
        User $user,
        ContentScheduleItem $item,
        YoutubeChannel $channel,
        array $options = [],
    ): YoutubePublishJob {
        $item->loadMissing(['project.scenes.shots.imageAsset', 'outputAsset', 'schedule']);
        $videoAsset = $item->outputAsset;
        if ($videoAsset === null || ! str_starts_with(strtolower((string) $videoAsset->mime), 'video/')) {
            throw new RuntimeException('Item Autopilot belum memiliki file video MP4 hasil render.');
        }

        $project = $item->project;
        $seo = is_array($project?->seo) ? $project->seo : [];
        $title = trim((string) ($options['title'] ?? $this->pickSeoTitle($seo, $project?->title ?: $item->topic)));
        $description = trim((string) ($options['description'] ?? $this->buildSeoDescription($seo, $item->topic)));
        $tags = ! empty($options['tags']) && is_array($options['tags']) ? $options['tags'] : $this->pickSeoTags($seo);
        $thumbAsset = $this->resolveProjectThumbnailAsset($user, $project, $videoAsset);

        $publishAt = $this->resolveRequestedPublishAt($options['publish_at'] ?? null, (int) ($options['jitter_minutes'] ?? 15), $channel);

        return YoutubePublishJob::query()->create([
            'user_id' => $user->id,
            'youtube_channel_id' => $channel->id,
            'source_type' => 'autopilot_item',
            'source_id' => $item->id,
            'video_asset_id' => $videoAsset->id,
            'thumbnail_asset_id' => $thumbAsset?->id,
            'playlist_title' => $options['playlist_title'] ?? $item->schedule?->title,
            'title' => Str::limit($title, 100, ''),
            'description' => $description,
            'tags' => $tags,
            'category_id' => (string) ($options['category_id'] ?? $channel->default_category_id ?: '24'),
            'default_language' => $item->language_code ?: 'id',
            'privacy_status' => (string) ($options['privacy_status'] ?? $channel->default_privacy ?: 'private'),
            'publish_at' => $publishAt,
            'upload_trigger_at' => $this->resolveUploadTriggerAt($publishAt),
            'status' => 'queued',
            'progress' => 0,
        ]);
    }

    /**
     * Schedule an entire Album (Full Album MP4 and/or all rendered Single MVs) across 1 channel OR round-robin multi-channel.
     *
     * @param  list<YoutubeChannel>  $channels
     * @param  array<string, mixed>  $options
     * @return list<YoutubePublishJob>
     */
    public function enqueueFromAlbumBatch(User $user, MusicAlbum $album, array $channels, array $options = []): array
    {
        if ($channels === []) {
            throw new RuntimeException('Pilih minimal 1 channel YouTube tujuan.');
        }

        $album->load(['compiledAsset', 'thumbnailAsset', 'tracks.renderedClipAsset', 'tracks.thumbnailAsset']);

        $includeFull = (bool) ($options['include_full_album'] ?? true);
        $includeTracks = (bool) ($options['include_tracks'] ?? true);
        $intervalHours = max(1, min(168, (int) ($options['interval_hours'] ?? 24)));
        $jitterMinutes = max(0, min(180, (int) ($options['jitter_minutes'] ?? 30)));
        $privacy = (string) ($options['privacy_status'] ?? 'private');
        $perChannelChunk = max(1, min(10, (int) ($options['per_channel_chunk'] ?? 1)));
        $createPlaylist = (bool) ($options['create_playlist'] ?? true);
        $playlistTitle = $createPlaylist ? trim((string) ($options['playlist_title'] ?? $album->title)) : null;

        $startBase = ! empty($options['start_at'])
            ? CarbonImmutable::parse((string) $options['start_at'], (string) config('studio.timezone', 'Asia/Jakarta'))->utc()
            : CarbonImmutable::now()->addMinutes(10)->utc();

        $queueCandidates = [];

        if ($includeFull && $album->compiledAsset !== null) {
            $seo = is_array($album->seo_package) ? $album->seo_package : [];
            $chaptersText = collect($album->compiled_chapters ?? [])
                ->map(fn (array $c): string => trim(($c['timestamp'] ?? '00:00').' '.($c['title'] ?? '')))
                ->implode("\n");

            $desc = $this->buildSeoDescription($seo, $album->theme_idea);
            if ($chaptersText !== '' && ! str_contains($desc, '00:00')) {
                $desc = trim($desc."\n\nDaftar Lagu / Chapters:\n".$chaptersText);
            }

            $thumb = $album->thumbnailAsset ?: $this->extractThumbnailFrameIfMissing($user, $album->compiledAsset);

            $queueCandidates[] = [
                'source_type' => 'music_album',
                'source_id' => $album->id,
                'video_asset' => $album->compiledAsset,
                'thumb_asset' => $thumb,
                'title' => $this->pickSeoTitle($seo, "{$album->title} - Full Album"),
                'description' => $desc,
                'tags' => $this->pickSeoTags($seo, [$album->genre, 'FullAlbum', 'MusicVideo']),
                'playlist' => $playlistTitle,
            ];
        }

        if ($includeTracks) {
            foreach ($album->tracks as $track) {
                if ($track->renderedClipAsset === null) {
                    continue;
                }

                $seo = is_array($track->seo_package) ? $track->seo_package : [];
                $thumb = $this->resolveTrackThumbnailAsset($user, $album, $track);

                $queueCandidates[] = [
                    'source_type' => 'music_track',
                    'source_id' => $track->id,
                    'video_asset' => $track->renderedClipAsset,
                    'thumb_asset' => $thumb,
                    'title' => $this->pickSeoTitle($seo, "{$track->title} - {$album->title}"),
                    'description' => $this->buildSeoDescription($seo, (string) ($track->lyrics ?: $album->theme_idea)),
                    'tags' => $this->pickSeoTags($seo, [$album->genre, 'OfficialMV', $track->title]),
                    'playlist' => $playlistTitle,
                ];
            }
        }

        if ($queueCandidates === []) {
            throw new RuntimeException('Belum ada video MP4 yang siap di-upload di album ini (kompilasi Album Penuh atau render Single MV terlebih dahulu).');
        }

        $created = [];
        $channelCount = count($channels);
        $perChannelCursor = [];

        foreach ($queueCandidates as $idx => $entry) {
            $channelIdx = intdiv($idx, $perChannelChunk) % $channelCount;
            /** @var YoutubeChannel $targetChannel */
            $targetChannel = $channels[$channelIdx];

            $stepIndexForChannel = $perChannelCursor[$targetChannel->id] ?? 0;
            $perChannelCursor[$targetChannel->id] = $stepIndexForChannel + 1;

            $slotBase = $startBase->addHours($stepIndexForChannel * $intervalHours);
            $publishAt = $this->computeSafePublishSlot($slotBase, $jitterMinutes, $targetChannel);

            $created[] = YoutubePublishJob::query()->create([
                'user_id' => $user->id,
                'youtube_channel_id' => $targetChannel->id,
                'source_type' => $entry['source_type'],
                'source_id' => $entry['source_id'],
                'video_asset_id' => $entry['video_asset']->id,
                'thumbnail_asset_id' => $entry['thumb_asset']?->id,
                'playlist_title' => $entry['playlist'],
                'title' => Str::limit($entry['title'], 100, ''),
                'description' => Str::limit($entry['description'], 5000, ''),
                'tags' => $entry['tags'],
                'category_id' => '10', // Music
                'default_language' => $album->language_code ?: 'id',
                'privacy_status' => $privacy,
                'publish_at' => $publishAt,
                'upload_trigger_at' => $this->resolveUploadTriggerAt($publishAt),
                'status' => 'queued',
                'progress' => 0,
            ]);
        }

        return $created;
    }

    public function enqueueFromLoopJob(
        User $user,
        MusicLoopJob $loopJob,
        YoutubeChannel $channel,
        array $options = [],
    ): YoutubePublishJob {
        $loopJob->loadMissing('outputAsset');
        $videoAsset = $loopJob->outputAsset;
        if ($videoAsset === null) {
            throw new RuntimeException('Video hasil Looping Relaksasi belum tersedia.');
        }

        $cfg = is_array($loopJob->config) ? $loopJob->config : [];
        $thumb = null;
        if (! empty($cfg['visual_asset_uuid'])) {
            $candidate = Asset::query()->where('uuid', (string) $cfg['visual_asset_uuid'])->where('user_id', $user->id)->first();
            if ($candidate !== null && $candidate->kind === AssetKind::Image) {
                $thumb = $candidate;
            }
        }
        $thumb ??= $this->extractThumbnailFrameIfMissing($user, $videoAsset);

        $dur = $this->formatLoopDurationBadge((int) $loopJob->target_duration_minutes);
        $defaultTitle = trim((string) ($options['title'] ?? "{$loopJob->title} ({$dur['label']} Relaksasi / Fokus)"));
        $defaultDesc = trim((string) ($options['description'] ?? "Musik relaksasi & ambient durasi {$dur['label']}: {$loopJob->title}.\nCocok untuk tidur nyenyak, belajar, kerja fokus, dan meditasi.\n\n#RelaxingMusic #SleepMusic #AmbientLoop"));
        $tags = ! empty($options['tags']) && is_array($options['tags'])
            ? $options['tags']
            : ['RelaxingMusic', 'SleepMusic', 'AmbientMusic', 'StudyMusic', $dur['tag']];

        $publishAt = $this->resolveRequestedPublishAt($options['publish_at'] ?? null, (int) ($options['jitter_minutes'] ?? 20), $channel);

        return YoutubePublishJob::query()->create([
            'user_id' => $user->id,
            'youtube_channel_id' => $channel->id,
            'source_type' => 'music_loop',
            'source_id' => $loopJob->id,
            'video_asset_id' => $videoAsset->id,
            'thumbnail_asset_id' => $thumb?->id,
            'playlist_title' => $options['playlist_title'] ?? null,
            'title' => Str::limit($defaultTitle, 100, ''),
            'description' => Str::limit($defaultDesc, 5000, ''),
            'tags' => $tags,
            'category_id' => (string) ($options['category_id'] ?? '10'),
            'default_language' => 'id',
            'privacy_status' => (string) ($options['privacy_status'] ?? $channel->default_privacy ?: 'private'),
            'publish_at' => $publishAt,
            'upload_trigger_at' => $this->resolveUploadTriggerAt($publishAt),
            'status' => 'queued',
            'progress' => 0,
        ]);
    }

    public function enqueueManualAsset(
        User $user,
        Asset $videoAsset,
        YoutubeChannel $channel,
        array $options = [],
    ): YoutubePublishJob {
        $bundle = $this->resolveAssetSeoBundle($user, $videoAsset, allowAi: true);

        $thumb = null;
        if (! empty($options['thumbnail_asset_uuid'])) {
            $thumb = Asset::query()->where('uuid', (string) $options['thumbnail_asset_uuid'])->where('user_id', $user->id)->first();
        }
        $thumb ??= $bundle['thumbnail_asset'];
        $thumb ??= $this->resolveProjectThumbnailAsset($user, $videoAsset->project, $videoAsset);

        $title = trim((string) ($options['title'] ?? '')) ?: $bundle['title'];
        $description = trim((string) ($options['description'] ?? '')) ?: $bundle['description'];
        $tags = ! empty($options['tags']) && is_array($options['tags']) ? $options['tags'] : $bundle['tags'];
        $playlistTitle = ! empty($options['playlist_title']) ? trim((string) $options['playlist_title']) : $bundle['playlist_title'];
        $categoryId = trim((string) ($options['category_id'] ?? '')) ?: $bundle['category_id'] ?: $channel->default_category_id ?: '22';
        $language = trim((string) ($options['default_language'] ?? '')) ?: $bundle['default_language'] ?: 'id';

        $publishAt = $this->resolveRequestedPublishAt($options['publish_at'] ?? null, (int) ($options['jitter_minutes'] ?? 15), $channel);

        return YoutubePublishJob::query()->create([
            'user_id' => $user->id,
            'youtube_channel_id' => $channel->id,
            'source_type' => $bundle['source_type'],
            'source_id' => $bundle['source_id'],
            'video_asset_id' => $videoAsset->id,
            'thumbnail_asset_id' => $thumb?->id,
            'playlist_title' => $playlistTitle,
            'title' => Str::limit($title, 100, ''),
            'description' => Str::limit($description, 5000, ''),
            'tags' => $tags,
            'category_id' => $categoryId,
            'default_language' => $language,
            'privacy_status' => (string) ($options['privacy_status'] ?? $channel->default_privacy ?: 'private'),
            'publish_at' => $publishAt,
            'upload_trigger_at' => $this->resolveUploadTriggerAt($publishAt),
            'status' => 'queued',
            'progress' => 0,
        ]);
    }

    /**
     * Resolve rich YouTube metadata (title, description, tags, playlist, thumbnail) for ANY video asset.
     *
     * @return array{
     *   source_type: string,
     *   source_id: ?int,
     *   title: string,
     *   description: string,
     *   tags: list<string>,
     *   playlist_title: ?string,
     *   category_id: string,
     *   default_language: string,
     *   thumbnail_asset: ?Asset
     * }
     */
    public function resolveAssetSeoBundle(User $user, Asset $videoAsset, bool $allowAi = false): array
    {
        // 1. Track Single MV
        $track = MusicAlbumTrack::query()
            ->with(['album.thumbnailAsset', 'thumbnailAsset'])
            ->where('rendered_clip_asset_id', $videoAsset->id)
            ->first();

        if ($track !== null && $track->album !== null) {
            $album = $track->album;
            if (empty($track->seo_package) && $allowAi) {
                try {
                    $track = $this->albumPlanner->generateTrackSeo($user, $album, $track);
                } catch (\Throwable) {
                    // Fallback to structured track metadata below
                }
            }

            $seo = is_array($track->seo_package) ? $track->seo_package : [];
            $title = $this->pickSeoTitle($seo, "{$track->title} — {$album->title}");
            $desc = $this->buildSeoDescription($seo, '');

            if ($desc === '') {
                $parts = array_filter([
                    "🎵 {$track->title}",
                    "💿 Album: {$album->title} ({$album->genre})",
                    $track->styles ? "🎼 Gaya Musik: {$track->styles}" : null,
                    $album->theme_idea ? "✨ {$album->theme_idea}" : null,
                    ! $track->is_instrumental && $track->lyrics ? "📝 Lirik:\n".Str::limit(trim((string) $track->lyrics), 800, '...') : null,
                ]);
                $hashGenre = preg_replace('/[^a-zA-Z0-9]/', '', ucwords((string) $album->genre)) ?: 'Music';
                $desc = implode("\n\n", $parts)."\n\n#{$hashGenre} #OfficialMV #MusikAI #StudioProduksi";
            }

            $styleTags = array_values(array_filter(array_map('trim', explode(',', (string) ($track->styles ?? '')))));
            $tags = $this->pickSeoTags($seo, array_merge([$track->title, $album->title, $album->genre, 'OfficialMV'], $styleTags));

            return [
                'source_type' => 'music_track',
                'source_id' => $track->id,
                'title' => $title,
                'description' => $desc,
                'tags' => $tags,
                'playlist_title' => $album->title,
                'category_id' => '10',
                'default_language' => $album->language_code ?: 'id',
                'thumbnail_asset' => $track->thumbnailAsset ?: $album->thumbnailAsset,
            ];
        }

        // 2. Full Compiled Album
        $album = MusicAlbum::query()
            ->with('thumbnailAsset')
            ->where('compiled_asset_id', $videoAsset->id)
            ->first();

        if ($album !== null) {
            if (empty($album->seo_package) && $allowAi) {
                try {
                    $album = $this->albumPlanner->generateAlbumSeo($user, $album);
                } catch (\Throwable) {
                    // Fallback below
                }
            }

            $seo = is_array($album->seo_package) ? $album->seo_package : [];
            $chaptersText = collect($album->compiled_chapters ?? [])
                ->map(fn (array $c): string => trim(($c['timestamp'] ?? '00:00').' '.($c['title'] ?? '')))
                ->implode("\n");

            $desc = $this->buildSeoDescription($seo, "💿 Full Album: {$album->title} ({$album->genre})\n\n{$album->theme_idea}");
            if ($chaptersText !== '' && ! str_contains($desc, '00:00')) {
                $desc = trim($desc."\n\n⏱ Daftar Lagu / Chapters:\n".$chaptersText);
            }

            return [
                'source_type' => 'music_album',
                'source_id' => $album->id,
                'title' => $this->pickSeoTitle($seo, "{$album->title} - Full Album"),
                'description' => $desc,
                'tags' => $this->pickSeoTags($seo, [$album->title, $album->genre, 'FullAlbum', 'MusicCompilation']),
                'playlist_title' => $album->title,
                'category_id' => '10',
                'default_language' => $album->language_code ?: 'id',
                'thumbnail_asset' => $album->thumbnailAsset,
            ];
        }

        // 3. Music Loop Job
        $loopJob = MusicLoopJob::query()
            ->where('output_asset_id', $videoAsset->id)
            ->first();

        if ($loopJob !== null) {
            $dur = $this->formatLoopDurationBadge((int) $loopJob->target_duration_minutes);
            $cfg = is_array($loopJob->config) ? $loopJob->config : [];
            $thumb = null;
            if (! empty($cfg['visual_asset_uuid'])) {
                $cand = Asset::query()->where('uuid', (string) $cfg['visual_asset_uuid'])->where('user_id', $user->id)->first();
                if ($cand !== null && $cand->kind === AssetKind::Image) {
                    $thumb = $cand;
                }
            }

            return [
                'source_type' => 'music_loop',
                'source_id' => $loopJob->id,
                'title' => "{$loopJob->title} ({$dur['label']} Relaksasi / Fokus)",
                'description' => "🎧 {$loopJob->title}\nDurasi: {$dur['label']} tanpa jeda untuk tidur nyenyak, belajar fokus, relaksasi, maupun meditasi.\n\n#RelaxingMusic #SleepMusic #AmbientLoop #StudyMusic",
                'tags' => ['RelaxingMusic', 'SleepMusic', 'AmbientMusic', 'StudyMusic', $dur['tag'], Str::limit($loopJob->title, 30, '')],
                'playlist_title' => null,
                'category_id' => '10',
                'default_language' => 'id',
                'thumbnail_asset' => $thumb,
            ];
        }

        // 4. Project (Autopilot Cerita / Video AI / Motion / Visualizer / Ad)
        $videoAsset->loadMissing('project.scenes');
        $project = $videoAsset->project;
        $schedItem = ContentScheduleItem::query()->with('schedule')->where('output_asset_id', $videoAsset->id)->first();

        if ($project !== null) {
            $seo = is_array($project->seo) ? $project->seo : [];
            if (empty($seo['description']) && $allowAi) {
                $aiSeo = $this->tryGenerateProjectSeo($user, $project);
                if ($aiSeo !== null) {
                    $project->forceFill(['seo' => $aiSeo])->save();
                    $seo = $aiSeo;
                }
            }

            $narrationPreview = trim((string) (
                $project->render_settings['voice_script']
                ?? $project->render_settings['motion_script']
                ?? $project->scenes->pluck('narration_text')->filter()->implode(' ')
            ));

            $fallbackDesc = $narrationPreview !== ''
                ? Str::limit($narrationPreview, 420, '...')."\n\n#CeritaAI #VideoAI #StudioProduksi"
                : "🎬 {$project->title}\n\n#VideoAI #KontenKreatif #StudioProduksi";

            return [
                'source_type' => $schedItem !== null ? 'autopilot_item' : 'manual_asset',
                'source_id' => $schedItem?->id ?? $project->id,
                'title' => $this->pickSeoTitle($seo, $project->title ?: ($schedItem?->topic ?: 'Video Studio Produksi')),
                'description' => $this->buildSeoDescription($seo, $fallbackDesc),
                'tags' => $this->pickSeoTags($seo, [$project->title, 'StudioProduksi', 'KontenAI']),
                'playlist_title' => $schedItem?->schedule?->title,
                'category_id' => '24',
                'default_language' => $project->language_code ?: 'id',
                'thumbnail_asset' => null,
            ];
        }

        // Fallback generic asset
        $meta = is_array($videoAsset->meta) ? $videoAsset->meta : [];
        $baseTitle = trim((string) ($meta['track_title'] ?? $meta['album_title'] ?? $meta['title'] ?? $meta['original_name'] ?? 'Video Studio Produksi'));

        return [
            'source_type' => 'manual_asset',
            'source_id' => null,
            'title' => $baseTitle,
            'description' => "🎬 {$baseTitle}\n\nDiproduksi dengan Studio Produksi (https://studioproduksi.my.id)\n\n#StudioProduksi #VideoAI",
            'tags' => ['StudioProduksi', 'KontenAI', Str::limit(preg_replace('/[^a-zA-Z0-9\s]/', '', $baseTitle) ?: 'Video', 30, '')],
            'playlist_title' => null,
            'category_id' => '22',
            'default_language' => 'id',
            'thumbnail_asset' => null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function tryGenerateProjectSeo(User $user, Project $project): ?array
    {
        $snippet = trim((string) (
            $project->render_settings['voice_script']
            ?? $project->render_settings['motion_script']
            ?? $project->scenes->pluck('narration_text')->filter()->take(4)->implode(' ')
        ));

        try {
            return $this->keyPool->runWithRotation(
                $user,
                ApiKeyProvider::Gemini,
                function (UserApiKey $key) use ($project, $snippet): array {
                    $schema = [
                        'type' => 'object',
                        'required' => ['titles', 'description', 'tags', 'hashtags'],
                        'properties' => [
                            'titles' => ['type' => 'array', 'items' => ['type' => 'string']],
                            'description' => ['type' => 'string'],
                            'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
                            'hashtags' => ['type' => 'array', 'items' => ['type' => 'string']],
                        ],
                    ];

                    $prompt = "Buatkan metadata SEO YouTube menarik untuk video:\n"
                        ."Judul/Topik: {$project->title}\n"
                        ."Bahasa: {$project->language_code}\n"
                        .($snippet !== '' ? 'Cuplikan Naskah: '.Str::limit($snippet, 500) : '')
                        ."\nKembalikan JSON berisi 2 judul SEO (maks 90 karakter), deskripsi 2-3 paragraf lengkap dengan CTA & 5 hashtag, serta 12-15 tag keyword YouTube.";

                    return $this->textProvider->generateJson(
                        'Anda adalah pakar SEO YouTube.',
                        $prompt,
                        $schema,
                        $key,
                    );
                },
            );
        } catch (\Throwable) {
            return null;
        }
    }

    public function computeSafePublishSlot(
        CarbonInterface $baseTime,
        int $jitterMinutes,
        YoutubeChannel $channel,
    ): CarbonImmutable {
        $base = CarbonImmutable::instance($baseTime)->utc();
        if ($base->isBefore(now()->addMinutes(5))) {
            $base = CarbonImmutable::now()->addMinutes(5)->utc();
        }

        $offset = $jitterMinutes > 0 ? random_int(-$jitterMinutes, $jitterMinutes) : 0;
        $candidate = $base->addMinutes($offset);
        if ($candidate->isBefore(now()->addMinutes(3))) {
            $candidate = CarbonImmutable::now()->addMinutes(max(3, abs($offset)))->utc();
        }

        $minGap = max(30, (int) ($channel->min_gap_minutes ?: 180));

        // Enforce spacing against queued/completed jobs on the same channel so uploads never cluster.
        $existingTimes = YoutubePublishJob::query()
            ->where('youtube_channel_id', $channel->id)
            ->whereIn('status', ['queued', 'uploading', 'completed'])
            ->whereNotNull('publish_at')
            ->where('publish_at', '>=', $candidate->subMinutes($minGap))
            ->orderBy('publish_at')
            ->pluck('publish_at');

        foreach ($existingTimes as $t) {
            $tCarbon = CarbonImmutable::parse($t)->utc();
            if (abs($candidate->diffInMinutes($tCarbon)) < $minGap) {
                $candidate = $tCarbon->addMinutes($minGap + ($jitterMinutes > 0 ? random_int(0, min(30, $jitterMinutes)) : 0));
            }
        }

        return $candidate;
    }

    private function resolveRequestedPublishAt(mixed $rawPublishAt, int $jitterMinutes, YoutubeChannel $channel): ?CarbonImmutable
    {
        if (empty($rawPublishAt)) {
            return null; // Upload immediately
        }

        $parsed = CarbonImmutable::parse((string) $rawPublishAt, (string) config('studio.timezone', 'Asia/Jakarta'))->utc();

        return $this->computeSafePublishSlot($parsed, max(0, $jitterMinutes), $channel);
    }

    private function resolveUploadTriggerAt(?CarbonImmutable $publishAt): CarbonImmutable
    {
        if ($publishAt === null) {
            return CarbonImmutable::now()->utc();
        }

        // Upload 60 minutes prior to scheduled publishAt so YouTube completes HD processing first.
        $trigger = $publishAt->subMinutes(60);

        return $trigger->isBefore(now()) ? CarbonImmutable::now()->utc() : $trigger;
    }

    private function resolveProjectThumbnailAsset(User $user, ?Project $project, Asset $videoAsset): ?Asset
    {
        if ($project !== null) {
            $project->loadMissing('scenes.shots.imageAsset');
            foreach ($project->scenes as $scene) {
                foreach ($scene->shots as $shot) {
                    if ($shot->imageAsset !== null) {
                        return $shot->imageAsset;
                    }
                }
            }
        }

        return $this->extractThumbnailFrameIfMissing($user, $videoAsset);
    }

    private function resolveTrackThumbnailAsset(User $user, MusicAlbum $album, MusicAlbumTrack $track): ?Asset
    {
        if ($track->thumbnailAsset !== null) {
            return $track->thumbnailAsset;
        }
        if ($album->thumbnailAsset !== null) {
            return $album->thumbnailAsset;
        }

        $clips = is_array($track->video_clips) ? $track->video_clips : [];
        foreach ($clips as $clip) {
            if (! empty($clip['image_asset_id'])) {
                $asset = Asset::query()->find((int) $clip['image_asset_id']);
                if ($asset !== null) {
                    return $asset;
                }
            }
        }

        return $track->renderedClipAsset !== null
            ? $this->extractThumbnailFrameIfMissing($user, $track->renderedClipAsset)
            : null;
    }

    public function extractThumbnailFrameIfMissing(User $user, Asset $videoAsset): ?Asset
    {
        $disk = Storage::disk($videoAsset->disk);
        // Never block an HTTP enqueue request by downloading a multi-GB Drive-archived video just for a thumbnail;
        // UploadToYouTubeJob will stream the video in the background worker at publish time.
        if (! $disk->exists($videoAsset->path)) {
            return null;
        }

        $localVideo = $disk->path($videoAsset->path);
        $tmpJpg = sys_get_temp_dir().'/yt_frame_'.Str::uuid().'.jpg';
        $ffmpeg = (string) config('studio.render.ffmpeg_bin', 'ffmpeg');

        $proc = Process::timeout(25)->run([
            $ffmpeg, '-y', '-ss', '00:00:02', '-i', $localVideo,
            '-vframes', '1',
            '-vf', 'scale=1280:720:force_original_aspect_ratio=decrease,pad=1280:720:(ow-iw)/2:(oh-ih)/2',
            '-q:v', '3',
            $tmpJpg,
        ]);

        if (! $proc->successful() || ! is_file($tmpJpg) || filesize($tmpJpg) === 0) {
            @unlink($tmpJpg);

            return null;
        }

        try {
            $bytes = (string) file_get_contents($tmpJpg);

            return $this->assetService->storeBytes(
                user: $user,
                bytes: $bytes,
                kind: AssetKind::Image,
                source: AssetSource::External,
                mime: 'image/jpeg',
                extension: 'jpg',
                project: $videoAsset->project,
                width: 1280,
                height: 720,
                meta: ['youtube_auto_frame_from' => $videoAsset->uuid],
            );
        } finally {
            @unlink($tmpJpg);
        }
    }

    /**
     * @return array{label: string, tag: string}
     */
    private function formatLoopDurationBadge(int $minutes): array
    {
        $mins = max(1, $minutes);
        if ($mins < 60) {
            return [
                'label' => "{$mins} Menit",
                'tag' => "{$mins}Minutes",
            ];
        }

        $hours = round($mins / 60, 1);
        $hoursStr = rtrim(rtrim(number_format($hours, 1, '.', ''), '0'), '.');

        return [
            'label' => "{$hoursStr} Jam",
            'tag' => "{$hoursStr}Hours",
        ];
    }

    /**
     * @param  array<string, mixed>  $seo
     */
    private function pickSeoTitle(array $seo, string $fallback): string
    {
        $titles = is_array($seo['titles'] ?? null) ? $seo['titles'] : [];
        if (! empty($titles[0]) && is_string($titles[0])) {
            return trim($titles[0]);
        }
        if (! empty($seo['title']) && is_string($seo['title'])) {
            return trim($seo['title']);
        }

        return trim($fallback) ?: 'Studio Produksi Video';
    }

    /**
     * @param  array<string, mixed>  $seo
     */
    private function buildSeoDescription(array $seo, string $fallback): string
    {
        $desc = trim((string) ($seo['description'] ?? ''));
        if ($desc === '') {
            $desc = Str::limit(trim($fallback), 400, '...');
        }

        $hashtags = is_array($seo['hashtags'] ?? null) ? $seo['hashtags'] : [];
        if ($hashtags !== []) {
            $hashLine = implode(' ', array_slice(array_map(fn ($h): string => str_starts_with((string) $h, '#') ? (string) $h : "#{$h}", $hashtags), 0, 8));
            if (! str_contains($desc, $hashLine)) {
                $desc .= "\n\n{$hashLine}";
            }
        }

        return trim($desc);
    }

    /**
     * @param  array<string, mixed>  $seo
     * @param  list<string>  $extra
     * @return list<string>
     */
    private function pickSeoTags(array $seo, array $extra = []): array
    {
        $raw = is_array($seo['tags'] ?? null) ? $seo['tags'] : [];
        $merged = array_merge($raw, $extra);
        $clean = [];
        foreach ($merged as $item) {
            $t = Str::limit(trim(str_replace('#', '', (string) $item)), 35, '');
            if ($t !== '' && ! in_array(strtolower($t), array_map('strtolower', $clean), true)) {
                $clean[] = $t;
            }
        }

        return array_slice($clean, 0, 20);
    }
}
