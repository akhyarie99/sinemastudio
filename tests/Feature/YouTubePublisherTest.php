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
use App\Models\MusicLoopJob;
use App\Models\Project;
use App\Models\User;
use App\Models\UserDriveConnection;
use App\Models\YoutubeChannel;
use App\Models\YoutubePublishJob;
use App\Services\Storage\DriveArchiveService;
use App\Services\Studio\AssetService;
use App\Services\YouTube\YouTubeApiService;
use App\Services\YouTube\YouTubeDispatcherService;
use App\Services\YouTube\YouTubeSchedulerService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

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

it('hides admin Google Cloud guide from normal users and supports optional BYOK personal OAuth', function () {
    config([
        'services.google.client_id' => 'platform-client-id',
        'services.google.client_secret' => 'platform-client-secret',
    ]);

    $user = User::factory()->create(['credit_balance' => 10]);
    $this->actingAs($user);

    $this->get('/youtube')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('YouTube/Index')
            ->where('is_admin', false)
            ->where('custom_oauth.configured', false));

    $saveCustom = $this->postJson('/api/youtube/custom-oauth', [
        'label' => 'Agensi Kuota Pribadi',
        'client_id' => '999999999999-custom.apps.googleusercontent.com',
        'client_secret' => 'GOCSPX-custom-secret-123',
    ]);
    $saveCustom->assertOk();
    expect($saveCustom->json('custom_oauth.configured'))->toBeTrue();
    expect($saveCustom->json('custom_oauth.label'))->toBe('Agensi Kuota Pribadi');

    $customCh = YoutubeChannel::query()->create([
        'user_id' => $user->id,
        'channel_id' => 'UC_CUSTOM_BYOK',
        'channel_title' => 'Channel BYOK Agensi',
        'google_email' => 'agensi@gmail.com',
        'category_tag' => 'musik',
        'oauth_source' => 'custom',
        'custom_client_id' => '999999999999-custom.apps.googleusercontent.com',
        'custom_client_secret_encrypted' => Crypt::encryptString('GOCSPX-custom-secret-123'),
        'refresh_token_encrypted' => Crypt::encryptString('ref-byok-token'),
    ]);

    Http::fake([
        'https://oauth2.googleapis.com/token' => function ($req) {
            expect($req['client_id'])->toBe('999999999999-custom.apps.googleusercontent.com');
            expect($req['client_secret'])->toBe('GOCSPX-custom-secret-123');

            return Http::response(['access_token' => 'byok-access-tok', 'expires_in' => 3600], 200);
        },
    ]);

    $tok = app(\App\Services\YouTube\YouTubeApiService::class)->ensureAccessToken($customCh);
    expect($tok)->toBe('byok-access-tok');

    $this->deleteJson('/api/youtube/custom-oauth')
        ->assertOk()
        ->assertJsonPath('custom_oauth.configured', false);
});

it('connects a YouTube channel from another unauthenticated browser profile via signed connect link', function () {
    config([
        'services.google.client_id' => 'platform-client-id',
        'services.google.client_secret' => 'platform-client-secret',
    ]);

    $owner = User::factory()->create(['credit_balance' => 10]);
    $this->actingAs($owner);

    // 1. Browser Profile A generates cross-profile signed connect link
    $linkRes = $this->postJson('/api/youtube/connect-link', [
        'category' => 'cerita',
        'mode' => 'platform',
    ]);
    $linkRes->assertOk();
    $connectUrl = (string) $linkRes->json('url');
    expect($connectUrl)->toContain('/youtube/link-connect/');

    // 2. Simulate Browser Profile B (NOT logged in to Studio Produksi!)
    auth()->logout();
    session()->invalidate();

    $path = parse_url($connectUrl, PHP_URL_PATH);
    $redir = $this->get((string) $path);
    $redir->assertRedirect();
    $googleUrl = (string) $redir->headers->get('Location');
    expect($googleUrl)->toContain('accounts.google.com');

    parse_str((string) parse_url($googleUrl, PHP_URL_QUERY), $query);
    $state = (string) ($query['state'] ?? '');
    expect($state)->toStartWith('ytx_');

    // 3. Mock Socialite token exchange + YouTube channels.list callback arriving on Profile B as guest
    $socialiteUser = new \Laravel\Socialite\Two\User();
    $socialiteUser->id = 'goog-sub-999';
    $socialiteUser->email = 'channelb@gmail.com';
    $socialiteUser->name = 'Channel B Owner';
    $socialiteUser->token = 'cross-access-tok';
    $socialiteUser->refreshToken = 'cross-refresh-tok';
    $socialiteUser->expiresIn = 3600;

    \Laravel\Socialite\Facades\Socialite::shouldReceive('buildProvider')
        ->once()
        ->andReturn(new class($socialiteUser) {
            public function __construct(private readonly \Laravel\Socialite\Two\User $u) {}
            public function stateless(): static { return $this; }
            public function user(): \Laravel\Socialite\Two\User { return $this->u; }
        });

    Http::fake([
        'https://www.googleapis.com/youtube/v3/channels*' => Http::response([
            'items' => [[
                'id' => 'UC_CROSS_BROWSER_01',
                'snippet' => [
                    'title' => 'Channel Lintas Profil',
                    'customUrl' => '@lintasprofil',
                ],
            ]],
        ], 200),
    ]);

    $cb = $this->get('/auth/youtube/callback?code=auth_code_123&state='.urlencode($state));
    $cb->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('YouTube/LinkResult')
            ->where('ok', true)
            ->where('target_email', $owner->email));

    $saved = YoutubeChannel::query()->where('channel_id', 'UC_CROSS_BROWSER_01')->first();
    expect($saved)->not->toBeNull();
    expect($saved->user_id)->toBe($owner->id);
    expect($saved->google_email)->toBe('channelb@gmail.com');
    expect($saved->category_tag)->toBe('cerita');
});

it('resolves human readable video asset titles and locks already uploaded videos from re-selection', function () {
    $user = User::factory()->create(['credit_balance' => 10]);
    $this->actingAs($user);

    $ch = YoutubeChannel::query()->create([
        'user_id' => $user->id,
        'channel_id' => 'UC_LOCK_TEST',
        'channel_title' => 'Channel Utama',
        'category_tag' => 'cerita',
        'refresh_token_encrypted' => Crypt::encryptString('ref-tok'),
    ]);

    /** @var AssetService $assetSvc */
    $assetSvc = app(AssetService::class);
    $mp4 = $assetSvc->storeBytes(
        user: $user,
        bytes: str_repeat('MP4', 50),
        kind: AssetKind::Render,
        source: AssetSource::External,
        mime: 'video/mp4',
        extension: 'mp4',
        meta: ['track_title' => 'Senandung Hujan Malam'],
    );

    $this->get('/youtube')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('ready_sources.video_assets.0.title', 'Senandung Hujan Malam')
            ->where('ready_sources.video_assets.0.already_uploaded', false));

    // Queue asset once (title empty -> auto resolved to "Senandung Hujan Malam")
    $res = $this->postJson('/api/youtube/queue/asset', [
        'asset_uuid' => $mp4->uuid,
        'channel_uuid' => $ch->uuid,
        'publish_at' => now()->addHour()->toIso8601String(),
        'dispatch_now' => false,
    ]);
    $res->assertCreated();
    expect($res->json('jobs.0.title'))->toBe('Senandung Hujan Malam');
    expect($res->json('ready_sources.video_assets.0.already_uploaded'))->toBeTrue();

    // Attempting to queue the exact same video again is blocked (422)
    $dup = $this->postJson('/api/youtube/queue/asset', [
        'asset_uuid' => $mp4->uuid,
        'channel_uuid' => $ch->uuid,
        'dispatch_now' => false,
    ]);
    $dup->assertStatus(422);

    // Deleting the queued job unlocks the video again
    $jobUuid = (string) $res->json('jobs.0.uuid');
    $del = $this->deleteJson("/api/youtube/jobs/{$jobUuid}");
    $del->assertOk();
    expect($del->json('ready_sources.video_assets.0.already_uploaded'))->toBeFalse();
});

it('auto-populates rich title, description, tags, playlist, and thumbnail when queuing an album track from manual MP4 tab', function () {
    $user = User::factory()->create(['credit_balance' => 10]);
    $this->actingAs($user);

    $ch = YoutubeChannel::query()->create([
        'user_id' => $user->id,
        'channel_id' => 'UC_SEO_RICH',
        'channel_title' => 'Channel Musik Santai',
        'category_tag' => 'musik',
        'refresh_token_encrypted' => Crypt::encryptString('ref-seo'),
    ]);

    /** @var AssetService $assetSvc */
    $assetSvc = app(AssetService::class);
    $fakePng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
    $thumb = $assetSvc->storeBytes($user, (string) $fakePng, AssetKind::Image, AssetSource::Cloudflare, 'image/png', 'png');
    $mvMp4 = $assetSvc->storeBytes($user, str_repeat('MP4', 40), AssetKind::Render, AssetSource::External, 'video/mp4', 'mp4');

    $album = MusicAlbum::query()->create([
        'user_id' => $user->id,
        'title' => 'Serenity Beyond',
        'theme_idea' => 'Musik instrumental tenang untuk malam hari',
        'genre' => 'Ambient Relaxation',
        'language_code' => 'en',
        'aspect_ratio' => '16:9',
        'track_count' => 1,
        'thumbnail_asset_id' => $thumb->id,
    ]);

    MusicAlbumTrack::query()->create([
        'music_album_id' => $album->id,
        'position' => 1,
        'title' => 'Raindrop Rhythm',
        'styles' => 'lofi, ambient piano, soft rain',
        'is_instrumental' => false,
        'lyrics' => 'City sleeps under the rain tonight',
        'rendered_clip_asset_id' => $mvMp4->id,
        'status' => 'mv_ready',
    ]);

    $suggest = $this->postJson('/api/youtube/suggest-seo', ['asset_uuid' => $mvMp4->uuid]);
    $suggest->assertOk();
    expect($suggest->json('seo.description'))->toContain('Serenity Beyond')
        ->and($suggest->json('seo.tags'))->toContain('Raindrop Rhythm')
        ->and($suggest->json('seo.playlist_title'))->toBe('Serenity Beyond');

    $queued = $this->postJson('/api/youtube/queue/asset', [
        'asset_uuid' => $mvMp4->uuid,
        'channel_uuid' => $ch->uuid,
        'publish_at' => now()->addHour()->toIso8601String(),
        'dispatch_now' => false,
    ]);
    $queued->assertCreated();

    $job = YoutubePublishJob::query()->where('video_asset_id', $mvMp4->id)->firstOrFail();
    expect($job->source_type)->toBe('music_track')
        ->and($job->thumbnail_asset_id)->toBe($thumb->id)
        ->and($job->playlist_title)->toBe('Serenity Beyond')
        ->and($job->category_id)->toBe('10')
        ->and($job->description)->toContain('Serenity Beyond')
        ->and($job->description)->toContain('City sleeps under the rain tonight')
        ->and($job->tags)->toContain('Raindrop Rhythm');
});

it('streams a Drive-archived 3h loop video to disk for scheduled YouTube upload and re-archives VPS copy afterwards', function () {
    config([
        'services.google.client_id' => 'test-client-id',
        'services.google.client_secret' => 'test-client-secret',
    ]);

    $user = User::factory()->create(['credit_balance' => 10]);
    $this->actingAs($user);

    UserDriveConnection::query()->create([
        'user_id' => $user->id,
        'drive_email' => 'driveowner@gmail.com',
        'refresh_token_encrypted' => Crypt::encryptString('drive-ref'),
        'auto_backup' => false,
        'retention_days' => 7,
    ]);

    $ch = YoutubeChannel::query()->create([
        'user_id' => $user->id,
        'channel_id' => 'UC_LOOP_YT_01',
        'channel_title' => 'Relaxation Loop Channel',
        'access_token_encrypted' => Crypt::encryptString('yt-tok'),
        'token_expires_at' => now()->addHour(),
        'refresh_token_encrypted' => Crypt::encryptString('yt-ref'),
    ]);

    $assetSvc = app(AssetService::class);
    $loopAsset = $assetSvc->storeBytes($user, str_repeat('MP4', 50), AssetKind::Render, AssetSource::External, 'video/mp4', 'mp4', durationMs: 10800000);
    // Simulate archived-only state on Google Drive (0 bytes remaining on VPS)
    Storage::disk($loopAsset->disk)->delete($loopAsset->path);
    $loopAsset->forceFill([
        'drive_file_id' => 'drv-loop-3h-id',
        'drive_web_url' => 'https://drive.google.com/file/d/drv-loop-3h-id/view',
        'purged_from_vps_at' => now(),
    ])->save();
    $user->forceFill(['storage_used_bytes' => 0])->save();

    $loopJob = MusicLoopJob::query()->create([
        'user_id' => $user->id,
        'title' => 'Whispering Desert Rain — Loop Relaksasi',
        'source_mode' => 'compose',
        'status' => 'completed',
        'progress' => 100,
        'target_duration_minutes' => 180,
        'render_profile' => 'sharp_1080p',
        'output_asset_id' => $loopAsset->id,
        'output_size_bytes' => $loopAsset->size_bytes,
        'output_duration_seconds' => 10800,
        'drive_file_id' => 'drv-loop-3h-id',
        'drive_web_url' => 'https://drive.google.com/file/d/drv-loop-3h-id/view',
        'auto_purged_from_vps_at' => now(),
    ]);

    $queued = $this->postJson("/api/youtube/queue/loop/{$loopJob->uuid}", [
        'channel_uuid' => $ch->uuid,
        'publish_at' => now()->addHours(2)->toIso8601String(),
        'dispatch_now' => false,
    ])->assertCreated();

    $ytJob = YoutubePublishJob::query()->where('video_asset_id', $loopAsset->id)->firstOrFail();

    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'fresh-drive-tok', 'expires_in' => 3600], 200),
        'https://www.googleapis.com/drive/v3/files/drv-loop-3h-id*' => function ($req) {
            if (($req['alt'] ?? null) === 'media') {
                return Http::response(str_repeat('VIDEO_STREAM', 20), 200);
            }

            return Http::response(['id' => 'drv-loop-3h-id', 'trashed' => false], 200);
        },
        'https://www.googleapis.com/upload/youtube/v3/videos*' => Http::response('', 200, [
            'Location' => 'https://upload.googleapis.com/yt-resumable/loop-1',
        ]),
        'https://upload.googleapis.com/yt-resumable/loop-1' => Http::response([
            'id' => 'YT_LOOP_VID_99',
        ], 200),
    ]);

    (new UploadToYouTubeJob($ytJob->id))->handle(app(YouTubeApiService::class), app(DriveArchiveService::class));

    expect($ytJob->fresh()->status)->toBe('completed')
        ->and($ytJob->fresh()->youtube_video_id)->toBe('YT_LOOP_VID_99')
        ->and($loopAsset->fresh()->isArchivedToDrive())->toBeTrue()
        ->and(Storage::disk($loopAsset->disk)->exists($loopAsset->path))->toBeFalse()
        ->and($user->fresh()->storage_used_bytes)->toBe(0);

    // Also verify 30-minute loop formats duration cleanly as "30 Menit" instead of "1 Jam"
    $shortAsset = $assetSvc->storeBytes($user, str_repeat('MP4', 20), AssetKind::Render, AssetSource::External, 'video/mp4', 'mp4', durationMs: 1800000);
    $shortLoop = MusicLoopJob::query()->create([
        'user_id' => $user->id,
        'title' => 'Eternal Marble Radiance — Loop Relaksasi',
        'source_mode' => 'compose',
        'status' => 'completed',
        'progress' => 100,
        'target_duration_minutes' => 30,
        'render_profile' => 'compact_720p',
        'output_asset_id' => $shortAsset->id,
    ]);
    $this->postJson("/api/youtube/queue/loop/{$shortLoop->uuid}", [
        'channel_uuid' => $ch->uuid,
        'publish_at' => now()->addHours(3)->toIso8601String(),
        'dispatch_now' => false,
    ])->assertCreated();

    $shortYt = YoutubePublishJob::query()->where('video_asset_id', $shortAsset->id)->firstOrFail();
    expect($shortYt->title)->toContain('30 Menit Relaksasi / Fokus')
        ->and($shortYt->tags)->toContain('30Minutes');
});
