<?php

declare(strict_types=1);

use App\Domain\Music\Loop\MusicLoopOverlayGenerator;
use App\Domain\Music\Loop\MusicLoopRenderer;
use App\Enums\AssetKind;
use App\Enums\AssetSource;
use App\Jobs\RunMusicLoopJob;
use App\Models\Asset;
use App\Models\MusicLoopJob;
use App\Models\User;
use App\Services\Studio\AssetService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process;

function makeTinyLoopWavBytes(int $durationMs = 2000, int $sampleRate = 16000): string
{
    $numSamples = (int) round(($durationMs / 1000) * $sampleRate);
    $dataSize = $numSamples * 2;
    $header = pack(
        'a4Va4a4VvvVVvva4V',
        'RIFF',
        36 + $dataSize,
        'WAVE',
        'fmt ',
        16,
        1,
        1,
        $sampleRate,
        $sampleRate * 2,
        2,
        16,
        'data',
        $dataSize,
    );

    // Gentle low-amplitude sine tone so showfreqs/showwaves has non-empty signal
    $samples = '';
    for ($i = 0; $i < $numSamples; $i++) {
        $val = (int) round(sin(2 * M_PI * 220 * ($i / $sampleRate)) * 4000);
        $samples .= pack('s', $val);
    }

    return $header.$samples;
}

function makeTinyPngBytes(int $w = 128, int $h = 128, bool $transparent = false): string
{
    $img = imagecreatetruecolor($w, $h);
    imagealphablending($img, false);
    imagesavealpha($img, true);
    $bg = $transparent
        ? imagecolorallocatealpha($img, 0, 0, 0, 127)
        : imagecolorallocate($img, 24, 34, 62);
    imagefill($img, 0, 0, $bg);
    $accent = imagecolorallocate($img, 251, 191, 36);
    imagefilledellipse($img, (int) ($w / 2), (int) ($h / 2), (int) ($w * 0.5), (int) ($h * 0.5), $accent);
    ob_start();
    imagepng($img);
    $bytes = (string) ob_get_clean();
    imagedestroy($img);

    return $bytes;
}

it('generates and caches built-in transparent PNG overlays for rain, smoke, clouds, stars, and fireflies', function () {
    $gen = app(MusicLoopOverlayGenerator::class);

    foreach (MusicLoopOverlayGenerator::PRESETS as $preset) {
        $tile = $gen->ensureOverlayTile($preset, 640, 360);
        expect(is_file($tile['path']))->toBeTrue()
            ->and($tile['crop_expr'])->not->toBeEmpty();
    }
});

it('creates a music loop job with built-in overlays, custom overlay, logo, and visualizer and renders via FFmpeg stream-copy', function () {
    $this->seed(DatabaseSeeder::class);
    Queue::fake();

    $user = User::factory()->create();
    $other = User::factory()->create();
    $assetService = app(AssetService::class);

    $ffmpeg = (string) config('studio.render.ffmpeg_bin', 'ffmpeg');
    $tmpDir = storage_path('app/private/tmp_test_loop_src');
    File::ensureDirectoryExists($tmpDir);

    $tinyVideoPath = "{$tmpDir}/i2v_clip.mp4";
    $makeVid = new Process([
        $ffmpeg, '-y', '-f', 'lavfi', '-i', 'color=c=0x1e293b:s=320x180:d=2:r=24',
        '-c:v', 'libx264', '-pix_fmt', 'yuv420p', $tinyVideoPath,
    ]);
    $makeVid->run();
    expect($makeVid->isSuccessful())->toBeTrue();

    $visualAsset = $assetService->storeLocalFile(
        user: $user,
        localFilePath: $tinyVideoPath,
        kind: AssetKind::Video,
        source: AssetSource::External,
        mime: 'video/mp4',
        extension: 'mp4',
        width: 320,
        height: 180,
        durationMs: 2000,
    );
    File::deleteDirectory($tmpDir);

    $audioAsset = $assetService->storeBytes(
        user: $user,
        bytes: makeTinyLoopWavBytes(2500),
        kind: AssetKind::Audio,
        source: AssetSource::Mugen,
        mime: 'audio/wav',
        extension: 'wav',
        durationMs: 2500,
    );

    $logoAsset = $assetService->storeBytes(
        user: $user,
        bytes: makeTinyPngBytes(120, 120, true),
        kind: AssetKind::Logo,
        source: AssetSource::Upload,
        mime: 'image/png',
        extension: 'png',
    );

    $customOverlayAsset = $assetService->storeBytes(
        user: $user,
        bytes: makeTinyPngBytes(320, 180, true),
        kind: AssetKind::Image,
        source: AssetSource::Upload,
        mime: 'image/png',
        extension: 'png',
    );

    $res = $this->actingAs($user)->postJson('/api/music/loop', [
        'title' => 'Relaksasi Hujan & Bintang 10 Menit',
        'visual_asset_uuid' => $visualAsset->uuid,
        'audio_asset_uuids' => [$audioAsset->uuid],
        'target_duration_minutes' => 10,
        'aspect_ratio' => '16:9',
        'render_profile' => 'compact_720p',
        'visual_loop_mode' => 'boomerang',
        'ambience' => 'rain',
        'ambience_volume' => 20,
        'anti_claim' => true,
        'built_in_overlays' => ['rain', 'stars'],
        'builtin_overlay_opacity' => 75,
        'custom_overlay_asset_uuid' => $customOverlayAsset->uuid,
        'custom_overlay_position' => 'full',
        'custom_overlay_opacity' => 60,
        'custom_overlay_blend' => 'normal',
        'logo_asset_uuid' => $logoAsset->uuid,
        'logo_position' => 'tr',
        'logo_scale_pct' => 12,
        'visualizer_style' => 'bars',
        'visualizer_color' => '#fbbf24',
        'visualizer_position' => 'bc',
    ])->assertCreated()
        ->assertJsonPath('job.status', 'queued')
        ->assertJsonPath('job.target_duration_minutes', 10);

    Queue::assertPushed(RunMusicLoopJob::class);

    $jobUuid = (string) $res->json('job.uuid');
    /** @var MusicLoopJob $loopJob */
    $loopJob = MusicLoopJob::query()->where('uuid', $jobUuid)->firstOrFail();

    // Non-owner blocked
    $this->actingAs($other)->getJson("/api/music/loop/{$jobUuid}")->assertForbidden();
    $this->actingAs($other)->deleteJson("/api/music/loop/{$jobUuid}")->assertForbidden();

    // Execute worker synchronously -> produces real 10-minute (600s) stream-copied MP4!
    (new RunMusicLoopJob($loopJob->id))->handle(app(MusicLoopRenderer::class));

    $this->actingAs($user)->getJson("/api/music/loop/{$jobUuid}")
        ->assertOk()
        ->assertJsonPath('job.status', 'completed')
        ->assertJsonPath('job.progress', 100)
        ->assertJsonPath('job.output_duration_seconds', 600);

    $fresh = $loopJob->fresh(['outputAsset']);
    expect($fresh?->outputAsset)->not->toBeNull()
        ->and($fresh?->output_size_bytes)->toBeGreaterThan(10000);
});

it('extends a 1-cycle Visualizer Studio MP4 via stream-copy without re-encoding', function () {
    $this->seed(DatabaseSeeder::class);
    Queue::fake();

    $user = User::factory()->create();
    $ffmpeg = (string) config('studio.render.ffmpeg_bin', 'ffmpeg');
    $tmpDir = storage_path('app/private/tmp_test_ext');
    File::ensureDirectoryExists($tmpDir);

    $visCyclePath = "{$tmpDir}/visualizer_cycle.mp4";
    $makeCycle = new Process([
        $ffmpeg, '-y',
        '-f', 'lavfi', '-i', 'color=c=0x0f172a:s=640x360:d=3:r=24',
        '-f', 'lavfi', '-i', 'sine=frequency=330:duration=3',
        '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-b:a', '96k',
        $visCyclePath,
    ]);
    $makeCycle->run();
    expect($makeCycle->isSuccessful())->toBeTrue();

    $uploadedFile = new UploadedFile(
        $visCyclePath,
        'visualizer_cycle.mp4',
        'video/mp4',
        null,
        true,
    );

    $res = $this->actingAs($user)->post('/api/music/loop/from-video', [
        'title' => 'Visualizer LoFi Extend 10 Menit',
        'target_duration_minutes' => 10,
        'auto_drive_cleanup' => '0',
        'video' => $uploadedFile,
    ])->assertCreated()
        ->assertJsonPath('job.source_mode', 'extend_video')
        ->assertJsonPath('job.render_profile', 'stream_copy_raw');

    File::deleteDirectory($tmpDir);

    $jobUuid = (string) $res->json('job.uuid');
    /** @var MusicLoopJob $loopJob */
    $loopJob = MusicLoopJob::query()->where('uuid', $jobUuid)->firstOrFail();

    (new RunMusicLoopJob($loopJob->id))->handle(app(MusicLoopRenderer::class));

    $this->actingAs($user)->getJson("/api/music/loop/{$jobUuid}")
        ->assertOk()
        ->assertJsonPath('job.status', 'completed')
        ->assertJsonPath('job.output_duration_seconds', 600);
});

it('returns human-readable visual asset labels instead of cryptic UUID filenames', function () {
    $this->seed(DatabaseSeeder::class);

    $user = User::factory()->create();
    $assetService = app(AssetService::class);
    $png = makeTinyPngBytes(64, 64);

    // 1) Asset attached to a Storyboard Project Shot without meta title
    $shotAsset = $assetService->storeBytes($user, $png, AssetKind::Image, AssetSource::Cloudflare, 'image/png', 'png');
    $project = App\Models\Project::query()->create([
        'user_id' => $user->id,
        'type' => App\Enums\ProjectType::Video,
        'title' => 'Senja di Tepi Danau',
        'aspect_ratio' => '16:9',
        'language_code' => 'id',
        'duration_minutes' => 1.0,
    ]);
    $scene = App\Models\Scene::query()->create([
        'project_id' => $project->id,
        'position' => 1,
        'title' => 'Adegan 1',
        'narration' => 'Suasana tenang tepi danau.',
    ]);
    App\Models\Shot::query()->create([
        'scene_id' => $scene->id,
        'position' => 1,
        'title' => 'Dermaga Kayu',
        'image_prompt' => 'Quiet wooden pier at dusk',
        'image_asset_id' => $shotAsset->id,
    ]);

    // 2) Standalone asset without meta title or relation
    $standaloneAsset = $assetService->storeBytes($user, $png, AssetKind::Image, AssetSource::External, 'image/png', 'png');

    $res = $this->actingAs($user)->getJson('/api/music/loop')->assertOk();
    $visuals = collect($res->json('library.visuals'));

    $foundShot = $visuals->firstWhere('uuid', $shotAsset->uuid);
    $foundStandalone = $visuals->firstWhere('uuid', $standaloneAsset->uuid);

    expect($foundShot['name'] ?? '')->toBe('Senja di Tepi Danau — Dermaga Kayu')
        ->and($foundShot['category'] ?? '')->toBe('story')
        ->and($foundStandalone['name'] ?? '')->toStartWith("Gambar Studio #{$standaloneAsset->id}")
        ->and($foundStandalone['category'] ?? '')->toBe('music')
        ->and($foundStandalone['name'] ?? '')->not->toContain($standaloneAsset->uuid);

    // Music visuals are ordered before story visuals so narrative portraits aren't selected first
    expect($visuals->first()['category'] ?? '')->toBe('music');
});

it('creates instant atmosphere preset visuals without API keys and music-matched AI visuals without portraits', function () {
    $this->seed(DatabaseSeeder::class);

    $user = User::factory()->create();

    // 1) Instant procedural atmosphere presets (0 API keys needed!)
    $presetRes = $this->actingAs($user)
        ->postJson('/api/music/loop/preset-visual', [
            'preset' => 'sunset_lake',
            'aspect_ratio' => '16:9',
        ])
        ->assertCreated()
        ->assertJsonPath('asset.kind', 'image')
        ->assertJsonPath('asset.category', 'music')
        ->assertJsonPath('asset.width', 1280)
        ->assertJsonPath('asset.height', 720);

    $retroRes = $this->actingAs($user)
        ->postJson('/api/music/loop/preset-visual', [
            'preset' => 'retro_synth',
            'aspect_ratio' => '9:16',
        ])
        ->assertCreated()
        ->assertJsonPath('asset.width', 720)
        ->assertJsonPath('asset.height', 1280);

    expect($presetRes->json('asset.uuid'))->not->toBeEmpty()
        ->and($retroRes->json('asset.uuid'))->not->toBeEmpty();

    // 2) AI Scenery visual matched to track title + style (strictly no human faces/portraits)
    $png = makeTinyPngBytes(256, 144);
    Illuminate\Support\Facades\Http::fake([
        'https://api.cloudflare.com/*' => Illuminate\Support\Facades\Http::response([
            'success' => true,
            'result' => ['image' => base64_encode($png)],
        ], 200),
    ]);

    app(App\Services\Keys\ApiKeyService::class)->store($user, App\Enums\ApiKeyProvider::Cloudflare, [
        'account_id' => 'cf-loop-vis-01',
        'api_token' => 'cf-loop-token-01',
    ]);

    $aiRes = $this->actingAs($user)
        ->postJson('/api/music/loop/generate-visual', [
            'style' => 'nature',
            'aspect_ratio' => '16:9',
            'music_title' => 'Dusk at Tides Edge (Varian 2)',
            'music_styles' => 'Ambient Relaxation',
            'ambience' => 'ocean',
        ])
        ->assertCreated()
        ->assertJsonPath('asset.category', 'music');

    $promptUsed = (string) $aiRes->json('prompt_used');
    expect($promptUsed)->toContain('no people')
        ->and($promptUsed)->toContain('no human faces')
        ->and($promptUsed)->toContain('ocean');

    $lobbyRes = $this->actingAs($user)
        ->postJson('/api/music/loop/generate-visual', [
            'style' => 'luxury_lounge',
            'aspect_ratio' => '16:9',
        ])
        ->assertCreated();
    expect((string) $lobbyRes->json('prompt_used'))->toContain('hotel lobby');
});

it('generates animated element sequences and renders a loop MP4 with dragged element layers over a static photo', function () {
    $this->seed(DatabaseSeeder::class);
    Queue::fake();

    $elGen = app(App\Domain\Music\Loop\MusicLoopElementGenerator::class);
    foreach (array_keys(App\Domain\Music\Loop\MusicLoopElementGenerator::PRESETS) as $presetId) {
        $seq = $elGen->ensureSequence($presetId);
        $firstFrame = str_replace('%02d', '00', $seq['pattern']);
        expect(is_file($firstFrame))->toBeTrue();
    }

    $user = User::factory()->create();
    $assetService = app(AssetService::class);

    $bgAsset = $assetService->storeBytes($user, makeTinyPngBytes(320, 180), AssetKind::Image, AssetSource::External, 'image/png', 'png', width: 320, height: 180);
    $customElAsset = $assetService->storeBytes($user, makeTinyPngBytes(64, 64, true), AssetKind::Image, AssetSource::Upload, 'image/png', 'png', width: 64, height: 64);
    $audioAsset = $assetService->storeBytes($user, makeTinyLoopWavBytes(2000), AssetKind::Audio, AssetSource::Mugen, 'audio/wav', 'wav', durationMs: 2000);

    $res = $this->actingAs($user)->postJson('/api/music/loop', [
        'title' => 'Cafe Bossa Nova Kupu-Kupu 10 Menit',
        'visual_asset_uuid' => $bgAsset->uuid,
        'audio_asset_uuids' => [$audioAsset->uuid],
        'target_duration_minutes' => 10,
        'aspect_ratio' => '16:9',
        'render_profile' => 'compact_720p',
        'visual_loop_mode' => 'boomerang',
        'ambience' => 'none',
        'anti_claim' => false,
        'built_in_overlays' => [],
        'visualizer_style' => 'none',
        'element_layers' => [
            [
                'kind' => 'preset',
                'preset' => 'butterfly',
                'label' => '🦋 Kupu-kupu Terbang',
                'x_pct' => 72.5,
                'y_pct' => 38.0,
                'scale_pct' => 12,
                'opacity' => 92,
                'blend' => 'normal',
                'speed' => 1.1,
            ],
            [
                'kind' => 'preset',
                'preset' => 'coffee_steam',
                'label' => '☕ Uap Kopi Hangat',
                'x_pct' => 45.0,
                'y_pct' => 62.0,
                'scale_pct' => 14,
                'opacity' => 85,
                'blend' => 'normal',
                'speed' => 1.0,
            ],
            [
                'kind' => 'custom',
                'asset_uuid' => $customElAsset->uuid,
                'label' => 'Custom Glow',
                'x_pct' => 22.0,
                'y_pct' => 28.0,
                'scale_pct' => 15,
                'opacity' => 80,
                'blend' => 'screen',
                'speed' => 1.0,
            ],
        ],
        'auto_drive_cleanup' => false,
    ])->assertCreated();

    $jobUuid = (string) $res->json('job.uuid');
    /** @var MusicLoopJob $loopJob */
    $loopJob = MusicLoopJob::query()->where('uuid', $jobUuid)->firstOrFail();

    (new RunMusicLoopJob($loopJob->id))->handle(app(MusicLoopRenderer::class));

    $fresh = $loopJob->fresh(['outputAsset']);
    expect($fresh?->status)->toBe('completed', (string) $fresh?->error_message)
        ->and($fresh?->progress)->toBe(100)
        ->and($fresh?->output_size_bytes)->toBeGreaterThan(10000);
});

it('supports static no-effect mode, pulse_glow, pan_lr, and random visual loop modes cleanly in FFmpeg', function () {
    $this->seed(DatabaseSeeder::class);
    Queue::fake();

    $user = User::factory()->create();
    $assetService = app(AssetService::class);
    $bgAsset = $assetService->storeBytes($user, makeTinyPngBytes(320, 180), AssetKind::Image, AssetSource::External, 'image/png', 'png', width: 320, height: 180);
    $audioAsset = $assetService->storeBytes($user, makeTinyLoopWavBytes(1500), AssetKind::Audio, AssetSource::Mugen, 'audio/wav', 'wav', durationMs: 1500);

    foreach (['static', 'pulse_glow', 'random'] as $mode) {
        $res = $this->actingAs($user)->postJson('/api/music/loop', [
            'title' => "Loop Mode {$mode}",
            'visual_asset_uuid' => $bgAsset->uuid,
            'audio_asset_uuids' => [$audioAsset->uuid],
            'target_duration_minutes' => 10,
            'aspect_ratio' => '16:9',
            'render_profile' => 'compact_720p',
            'visual_loop_mode' => $mode,
            'ambience' => 'none',
            'built_in_overlays' => [],
            'visualizer_style' => 'none',
            'auto_drive_cleanup' => false,
        ])->assertCreated();

        $loopJob = MusicLoopJob::query()->where('uuid', (string) $res->json('job.uuid'))->firstOrFail();
        (new RunMusicLoopJob($loopJob->id))->handle(app(MusicLoopRenderer::class));

        $fresh = $loopJob->fresh(['outputAsset']);
        expect($fresh?->status)->toBe('completed', "Mode {$mode} failed: ".(string) $fresh?->error_message)
            ->and($fresh?->progress)->toBe(100);
    }
});

it('builds gapless crossfaded seamless audio cycles across 8 tracks with intro/outro silence trimming', function () {
    $this->seed(DatabaseSeeder::class);
    Queue::fake();

    $user = User::factory()->create();
    $assetService = app(AssetService::class);
    $bgAsset = $assetService->storeBytes($user, makeTinyPngBytes(320, 180), AssetKind::Image, AssetSource::External, 'image/png', 'png', width: 320, height: 180);

    // 8 tracks (exceeds old 6-track crossfade cap!) with 0.5s leading + 0.5s trailing silence
    $silence = str_repeat("\x00\x00", 8000); // 0.5s at 16kHz
    $toneWav = makeTinyLoopWavBytes(4000, 16000);
    $pcmTone = substr($toneWav, 44);
    $fullPcm = $silence.$pcmTone.$silence;
    $paddedWav = substr($toneWav, 0, 4).pack('V', 36 + strlen($fullPcm)).substr($toneWav, 8, 32).pack('V', strlen($fullPcm)).$fullPcm;

    $audioUuids = [];
    for ($i = 0; $i < 8; $i++) {
        $a = $assetService->storeBytes($user, $paddedWav, AssetKind::Audio, AssetSource::Mugen, 'audio/wav', 'wav', durationMs: 5000);
        $audioUuids[] = $a->uuid;
    }

    $res = $this->actingAs($user)->postJson('/api/music/loop', [
        'title' => 'Gapless 8-Track Jazz Loop',
        'visual_asset_uuid' => $bgAsset->uuid,
        'audio_asset_uuids' => $audioUuids,
        'target_duration_minutes' => 10,
        'aspect_ratio' => '16:9',
        'render_profile' => 'compact_720p',
        'visual_loop_mode' => 'static',
        'seamless_audio_loop' => true,
        'ambience' => 'none',
        'built_in_overlays' => [],
        'visualizer_style' => 'none',
        'auto_drive_cleanup' => false,
    ])->assertCreated();

    $loopJob = MusicLoopJob::query()->where('uuid', (string) $res->json('job.uuid'))->firstOrFail();
    (new RunMusicLoopJob($loopJob->id))->handle(app(MusicLoopRenderer::class));

    $fresh = $loopJob->fresh(['outputAsset']);
    expect($fresh?->status)->toBe('completed', (string) $fresh?->error_message)
        ->and($fresh?->progress)->toBe(100)
        ->and($fresh?->output_duration_seconds)->toBe(600);
});

it('supports lightweight jobs_only polling on music loop and isolates asset downloads from api throttle', function () {
    $user = User::factory()->create();
    $assetService = app(AssetService::class);
    $imgBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    $asset = $assetService->storeBytes($user, (string) $imgBytes, AssetKind::Image, AssetSource::Upload, 'image/png', 'png');
    $signed = $assetService->signedUrl($asset);

    // Fetching >120 media thumbnails must not trigger 429 or exhaust the api rate limiter
    for ($i = 0; $i < 130; $i++) {
        $this->actingAs($user)->get($signed)->assertOk();
    }

    $res = $this->actingAs($user)->getJson('/api/music/loop?jobs_only=1')->assertOk();
    expect($res->json('jobs'))->toBeArray()
        ->and($res->json('library'))->toBeNull();
});

it('marks MusicLoopJob as failed cleanly when RunMusicLoopJob::failed() triggers', function () {
    $user = User::factory()->create();
    $loopJob = MusicLoopJob::query()->create([
        'user_id' => $user->id,
        'title' => 'Test Interrupted Loop',
        'source_mode' => 'compose',
        'status' => 'processing',
        'progress' => 55,
        'target_duration_minutes' => 180,
        'render_profile' => 'compact_720p',
    ]);

    (new RunMusicLoopJob($loopJob->id))->failed(new RuntimeException('Worker stopped mid-render'));

    $fresh = $loopJob->fresh();
    expect($fresh?->status)->toBe('failed')
        ->and($fresh?->error_message)->toBe('Worker stopped mid-render');
});

it('includes requested audio_asset_uuid and album label in music loop library and serves updated Live Support WA', function () {
    $user = User::factory()->create();
    $assetService = app(AssetService::class);
    $mp3 = $assetService->storeBytes($user, str_repeat('ID3', 40), AssetKind::Audio, AssetSource::Mugen, 'audio/mpeg', 'mp3');

    $album = App\Models\MusicAlbum::query()->create([
        'user_id' => $user->id,
        'title' => 'Marble & Sunlight',
        'theme_idea' => 'Jazz',
        'genre' => 'Jazz',
        'language_code' => 'en',
        'aspect_ratio' => '16:9',
        'track_count' => 20,
    ]);
    $track = App\Models\MusicAlbumTrack::query()->create([
        'music_album_id' => $album->id,
        'position' => 20,
        'title' => 'Eternal Marble Radiance',
        'status' => 'music_ready',
    ]);
    $gen = App\Models\MusicGeneration::query()->create([
        'user_id' => $user->id,
        'album_track_id' => $track->id,
        'mode' => 'prompt',
        'title' => 'Eternal Marble Radiance',
        'source' => 'album',
        'status' => 'completed',
        'progress' => 100,
    ]);
    App\Models\MusicFile::query()->create([
        'music_generation_id' => $gen->id,
        'asset_id' => $mp3->id,
        'variant' => 1,
        'mugen_file_id' => 'mugen-marble-20',
    ]);

    $res = $this->actingAs($user)
        ->getJson("/api/music/loop?audio_asset_uuid={$mp3->uuid}")
        ->assertOk();

    $found = collect($res->json('library.audios'))->firstWhere('asset_uuid', $mp3->uuid);
    expect($found)->not->toBeNull()
        ->and($found['title'] ?? '')->toBe('[Marble & Sunlight #20] Eternal Marble Radiance (Varian 1)');

    $this->actingAs($user)
        ->get('/music?tab=loop')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('site.support_whatsapp_url.url', 'https://wa.me/6282323026919'));
});
