<?php

declare(strict_types=1);

use App\Enums\AssetKind;
use App\Enums\AssetSource;
use App\Enums\ProjectType;
use App\Enums\ScheduleItemStatus;
use App\Enums\ScheduleStatus;
use App\Jobs\UploadToYouTubeJob;
use App\Models\ContentSchedule;
use App\Models\ContentScheduleItem;
use App\Models\MusicAlbum;
use App\Models\MusicAlbumTrack;
use App\Models\Project;
use App\Models\User;
use App\Models\YoutubeChannel;
use App\Models\YoutubePublishJob;
use App\Services\Studio\AssetService;
use App\Services\YouTube\YouTubeDispatcherService;
use App\Services\YouTube\YouTubeSchedulerService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

it('supports multi-channel YouTube scheduling for Autopilot Cerita and Music Albums with upload, thumbnail, and playlist', function () {
    config([
        'services.google.client_id' => 'test-client-id',
        'services.google.client_secret' => 'test-client-secret',
    ]);

    $user = User::factory()->create(['credit_balance' => 100]);
    $this->actingAs($user);

    $chCerita = YoutubeChannel::query()->create([
        'user_id' => $user->id,
        'channel_id' => 'UC_CERITA_001',
        'channel_title' => 'Channel Cerita Hikmah',
        'channel_handle' => '@ceritahikmah',
        'google_email' => 'cerita@gmail.com',
        'category_tag' => 'cerita',
        'refresh_token_encrypted' => Crypt::encryptString('ref-cerita-token'),
        'default_privacy' => 'private',
        'default_category_id' => '24',
        'daily_upload_limit' => 5,
        'min_gap_minutes' => 120,
    ]);

    $chMusikA = YoutubeChannel::query()->create([
        'user_id' => $user->id,
        'channel_id' => 'UC_MUSIK_A',
        'channel_title' => 'Channel Musik Lo-Fi A',
        'channel_handle' => '@lofi_a',
        'google_email' => 'musik1@gmail.com',
        'category_tag' => 'musik',
        'refresh_token_encrypted' => Crypt::encryptString('ref-musik-a'),
        'default_privacy' => 'private',
        'default_category_id' => '10',
        'daily_upload_limit' => 5,
        'min_gap_minutes' => 120,
    ]);

    $chMusikB = YoutubeChannel::query()->create([
        'user_id' => $user->id,
        'channel_id' => 'UC_MUSIK_B',
        'channel_title' => 'Channel Musik Ambient B',
        'channel_handle' => '@ambient_b',
        'google_email' => 'musik2@gmail.com',
        'category_tag' => 'musik',
        'refresh_token_encrypted' => Crypt::encryptString('ref-musik-b'),
        'default_privacy' => 'private',
        'default_category_id' => '10',
        'daily_upload_limit' => 5,
        'min_gap_minutes' => 120,
    ]);

    // 1. Verify /youtube hub page renders cleanly
    $this->get('/youtube')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('YouTube/Index')
            ->has('channels', 3));

    // 2. Verify Autopilot schedule binds to Channel Cerita & auto-queues rendered video item
    $resp = $this->postJson('/api/autopilot/schedules', [
        'title' => 'Seri Kisah Harian',
        'window_days' => 1,
        'start_date' => now()->addDay()->toDateString(),
        'daily_time' => '19:00',
        'project_type' => 'video',
        'duration_minutes' => 1,
        'aspect_ratio' => '16:9',
        'language_code' => 'id',
        'auto_render' => true,
        'start_now' => false,
        'youtube_channel_uuid' => $chCerita->uuid,
        'youtube_auto_publish' => true,
        'youtube_privacy' => 'private',
        'youtube_jitter_minutes' => 15,
        'items' => [
            ['topic' => 'Kisah Pemuda Jujur di Pasar Madinah'],
        ],
    ]);
    $resp->assertCreated();
    expect($resp->json('schedule.youtube_auto_publish'))->toBeTrue();
    expect($resp->json('schedule.youtube_channel_uuid'))->toBe($chCerita->uuid);

    /** @var AssetService $assetSvc */
    $assetSvc = app(AssetService::class);
    $fakeMp4 = str_repeat('MP4DATA_', 512);
    $fakePng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');

    $schedule = ContentSchedule::query()->where('user_id', $user->id)->firstOrFail();
    $item = ContentScheduleItem::query()->where('schedule_id', $schedule->id)->firstOrFail();

    $storyProject = Project::query()->create([
        'user_id' => $user->id,
        'type' => ProjectType::Video,
        'title' => 'Pemuda Jujur di Madinah',
        'language_code' => 'id',
        'seo' => [
            'titles' => ['Kisah Pemuda Jujur di Madinah | Cerita Hikmah'],
            'description' => 'Kisah teladan singkat penuh hikmah.',
            'tags' => ['CeritaIslami', 'Hikmah'],
            'hashtags' => ['CeritaHikmah'],
        ],
    ]);

    $storyMp4 = $assetSvc->storeBytes($user, $fakeMp4, AssetKind::Render, AssetSource::External, 'video/mp4', 'mp4', $storyProject);
    $item->forceFill([
        'project_id' => $storyProject->id,
        'output_asset_id' => $storyMp4->id,
        'status' => ScheduleItemStatus::Ready,
    ])->save();

    $ytScheduler = app(YouTubeSchedulerService::class);
    $queuedStory = $ytScheduler->enqueueFromAutopilotItem($item->fresh());
    expect($queuedStory)->not->toBeNull();
    expect($queuedStory->youtube_channel_id)->toBe($chCerita->id);
    expect($queuedStory->title)->toContain('Pemuda Jujur');

    // 3. Verify Album round-robin scheduling across Channel Musik A & Channel Musik B
    $album = MusicAlbum::query()->create([
        'user_id' => $user->id,
        'title' => 'Midnight Rain Lo-Fi',
        'theme_idea' => 'Santai tengah malam untuk belajar dan fokus',
        'genre' => 'Lo-Fi Beats',
        'language_code' => 'en',
        'aspect_ratio' => '16:9',
        'track_count' => 2,
        'status' => 'mv_ready',
        'seo_package' => [
            'titles' => ['Midnight Rain Lo-Fi - Full Study Album'],
            'description' => 'Album lo-fi santai.',
            'tags' => ['lofi', 'study'],
            'hashtags' => ['lofi'],
        ],
    ]);

    $thumbAsset = $assetSvc->storeBytes($user, (string) $fakePng, AssetKind::Image, AssetSource::Cloudflare, 'image/png', 'png');
    $albumAsset = $assetSvc->storeBytes($user, $fakeMp4, AssetKind::Render, AssetSource::External, 'video/mp4', 'mp4');
    $album->forceFill([
        'compiled_asset_id' => $albumAsset->id,
        'thumbnail_asset_id' => $thumbAsset->id,
        'compiled_chapters' => [['position' => 1, 'title' => 'Rainy Window', 'timestamp' => '00:00', 'duration_seconds' => 120]],
    ])->save();

    $t1Asset = $assetSvc->storeBytes($user, $fakeMp4, AssetKind::Render, AssetSource::External, 'video/mp4', 'mp4');
    MusicAlbumTrack::query()->create([
        'music_album_id' => $album->id,
        'position' => 1,
        'title' => 'Rainy Window',
        'rendered_clip_asset_id' => $t1Asset->id,
        'status' => 'mv_ready',
    ]);

    $albumRes = $this->postJson("/api/youtube/queue/album/{$album->uuid}", [
        'channel_uuids' => [$chMusikA->uuid, $chMusikB->uuid],
        'include_full_album' => true,
        'include_tracks' => true,
        'interval_hours' => 12,
        'jitter_minutes' => 10,
        'per_channel_chunk' => 1,
        'privacy_status' => 'private',
        'create_playlist' => true,
        'dispatch_now' => false,
    ]);
    $albumRes->assertCreated();
    expect($albumRes->json('created_count'))->toBe(2);

    $albumJobs = YoutubePublishJob::query()->whereIn('source_type', ['music_album', 'music_track'])->orderBy('id')->get();
    expect($albumJobs)->toHaveCount(2);
    expect($albumJobs[0]->youtube_channel_id)->toBe($chMusikA->id);
    expect($albumJobs[1]->youtube_channel_id)->toBe($chMusikB->id);

    // 4. Verify YouTube Upload Job executes full Resumable Upload + Thumbnail + Playlist cleanly with Http::fake
    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'yt-access-token',
            'expires_in' => 3600,
        ], 200),
        'https://www.googleapis.com/upload/youtube/v3/videos*' => Http::response('', 200, [
            'Location' => 'https://upload.googleapis.com/youtube/session/yt-1',
        ]),
        'https://upload.googleapis.com/youtube/session/yt-1' => Http::response([
            'id' => 'yt_vid_999',
        ], 200),
        'https://www.googleapis.com/upload/youtube/v3/thumbnails/set*' => Http::response([
            'items' => [['default' => ['url' => 'https://i.ytimg.com/vi/yt_vid_999/default.jpg']]],
        ], 200),
        'https://www.googleapis.com/youtube/v3/playlists?*' => Http::response(['items' => []], 200),
        'https://www.googleapis.com/youtube/v3/playlists?part=snippet,status' => Http::response(['id' => 'pl_001'], 200),
        'https://www.googleapis.com/youtube/v3/playlistItems*' => Http::response(['id' => 'pli_001'], 200),
    ]);

    $albumJob = $albumJobs[0];
    $albumJob->forceFill(['upload_trigger_at' => now()->subMinute()])->save();

    app()->call([new UploadToYouTubeJob($albumJob->id), 'handle']);

    $albumJob->refresh();
    expect($albumJob->status)->toBe('completed');
    expect($albumJob->youtube_video_id)->toBe('yt_vid_999');
    expect($albumJob->youtube_url)->toBe('https://www.youtube.com/watch?v=yt_vid_999');

    // Also test YouTubeDispatcherService picks due queued jobs safely
    $queuedStory->forceFill(['upload_trigger_at' => now()->subMinute()])->save();
    $dispatched = app(YouTubeDispatcherService::class)->dispatchDue($user->id);
    expect($dispatched)->toBeGreaterThanOrEqual(1);
});
