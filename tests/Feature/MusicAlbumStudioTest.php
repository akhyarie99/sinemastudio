<?php

declare(strict_types=1);

use App\Domain\Music\Dispatcher\MusicDispatcher;
use App\Domain\Music\Settings\MusicSettingsService;
use App\Enums\ApiKeyProvider;
use App\Enums\UserRole;
use App\Models\MusicAlbum;
use App\Models\MusicAlbumTrack;
use App\Models\MusicGeneration;
use App\Models\Project;
use App\Models\User;
use App\Services\Credits\CreditService;
use App\Services\Keys\ApiKeyService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

function makeSilenceWavBytes(int $durationMs = 1500, int $sampleRate = 16000): string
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

    return $header.str_repeat("\x00\x00", $numSamples);
}

it('moderates prompts before charging, respects max_parallel=2, downloads 2 mp3 files, and refunds on failure or timeout', function () {
    $this->seed(DatabaseSeeder::class);
    Queue::fake();

    $settings = app(MusicSettingsService::class);
    $settings->save([
        'api_key' => 'mgkey_test_secret_123456',
        'base_url' => 'https://mugen.dinogreen.id',
        'enabled' => true,
        'paused' => false,
        'max_parallel' => 2,
        'credit_cost' => 2,
        'mugen_cost_per_generate_idr' => 1500,
        'free_trial' => false,
    ]);

    $user = User::factory()->create(['credit_balance' => 0]);
    app(CreditService::class)->adjust($user, 10, note: 'Test saldo');
    $this->actingAs($user);

    // 1. Prompt mengandung artis berhak cipta ditolak sebelum potong kredit
    $blockedRes = $this->postJson('/api/music/generate', [
        'mode' => 'prompt',
        'title' => 'Lagu Pop',
        'prompt' => 'Lagu pop mirip gaya Taylor Swift di stadion',
    ]);
    $blockedRes->assertStatus(422);
    expect($user->fresh()->credit_balance)->toBe(10);
    expect(MusicGeneration::query()->where('user_id', $user->id)->where('status', 'blocked')->exists())->toBeTrue();

    // 2. Antrekan 3 lagu -> saldo berkurang 6 (10 -> 4)
    foreach ([1, 2, 3] as $n) {
        $okRes = $this->postJson('/api/music/generate', [
            'mode' => 'prompt',
            'title' => "Melodi Senja #{$n}",
            'prompt' => "Lagu akustik instrumental senja menenangkan ke-{$n}",
            'is_instrumental' => true,
        ]);
        $okRes->assertCreated();
    }
    expect($user->fresh()->credit_balance)->toBe(4);

    // 3. Dispatcher hanya mengirim max 2 paralel ke MuGen
    $genCounter = 0;
    $fakeMp3 = str_repeat('ID3_FAKE_MP3_PAYLOAD_', 60);
    Http::fake([
        'https://mugen.dinogreen.id/api/v1/generate' => function () use (&$genCounter) {
            $genCounter++;

            return Http::response(['task_id' => 'task_'.$genCounter], 200);
        },
        'https://mugen.dinogreen.id/api/v1/tasks/task_1' => Http::response([
            'status' => 'ready',
            'progress' => 100,
            'files' => [
                ['file_id' => 'file_1a', 'duration_seconds' => 120],
                ['file_id' => 'file_1b', 'duration_seconds' => 122],
            ],
        ], 200),
        'https://mugen.dinogreen.id/api/v1/tasks/task_2' => Http::response([
            'status' => 'failed',
            'error' => 'Generation failed on upstream engine',
        ], 200),
        'https://mugen.dinogreen.id/api/v1/tasks/task_3' => Http::response([
            'status' => 'pending',
            'progress' => 30,
        ], 200),
        'https://mugen.dinogreen.id/api/v1/download/*' => Http::response($fakeMp3, 200, ['Content-Type' => 'audio/mpeg']),
    ]);

    $dispatcher = app(MusicDispatcher::class);

    // Tick 1: submit task_1 dan task_2 (slot max=2 -> task_3 tetap queued)
    $tick1 = $dispatcher->tick();
    expect($tick1['submitted'])->toBe(2);
    expect(MusicGeneration::query()->where('status', 'queued')->count())->toBe(1);

    // Tick 2: poll task_1 (completed + 2 MP3 files) dan task_2 (failed + refund +2 kredit -> saldo 6), serta submit task_3!
    $tick2 = $dispatcher->tick();
    expect($tick2['completed'])->toBe(1);
    expect($tick2['failed'])->toBe(1);
    expect($tick2['submitted'])->toBe(1);
    expect($user->fresh()->credit_balance)->toBe(6);

    $gen1 = MusicGeneration::query()->where('mugen_task_id', 'task_1')->with('files.asset')->firstOrFail();
    expect($gen1->status)->toBe('completed');
    expect($gen1->files)->toHaveCount(2);
    expect($gen1->files[0]->asset)->not->toBeNull();

    $gen2 = MusicGeneration::query()->where('mugen_task_id', 'task_2')->firstOrFail();
    expect($gen2->status)->toBe('failed');
    expect($gen2->refunded_at)->not->toBeNull();

    // 4. Timeout > 20 menit me-refund task_3 otomatis (saldo 6 -> 8)
    $gen3 = MusicGeneration::query()->where('mugen_task_id', 'task_3')->firstOrFail();
    $gen3->forceFill(['submitted_at' => now()->subMinutes(25)])->save();
    $tick3 = $dispatcher->tick(dispatchNew: false);
    expect($tick3['timed_out'])->toBe(1);
    expect($gen3->fresh()->refunded_at)->not->toBeNull();
    expect($user->fresh()->credit_balance)->toBe(8);
});

it('pauses dispatcher on MuGen 400 quota exhausted without losing queued jobs or user credits', function () {
    $this->seed(DatabaseSeeder::class);
    Queue::fake();

    $settings = app(MusicSettingsService::class);
    $settings->save([
        'api_key' => 'mgkey_quota_empty',
        'enabled' => true,
        'paused' => false,
        'max_parallel' => 2,
        'credit_cost' => 2,
        'mugen_cost_per_generate_idr' => 1500,
        'free_trial' => false,
    ]);

    $user = User::factory()->create(['credit_balance' => 0]);
    app(CreditService::class)->adjust($user, 5, note: 'Test saldo');
    $this->actingAs($user);

    $this->postJson('/api/music/generate', [
        'mode' => 'prompt',
        'title' => 'Lagu Test Kuota',
        'prompt' => 'Acoustic morning coffee vibes, instrumental',
        'is_instrumental' => true,
    ])->assertCreated();

    Http::fake([
        'https://mugen.dinogreen.id/api/v1/generate' => Http::response([
            'detail' => 'Quota habis, silakan topup saldo MuGen Anda.',
        ], 400),
    ]);

    $result = app(MusicDispatcher::class)->tick();
    expect($result['paused'])->toBeTrue();
    expect($settings->isPaused())->toBeTrue();
    expect(MusicGeneration::query()->where('user_id', $user->id)->firstOrFail()->status)->toBe('queued');
});

it('creates AI album plan with character lock, exports Flow extension packet, compiles album MP4 with chapters, and enforces 403 ownership', function () {
    $this->seed(DatabaseSeeder::class);
    Queue::fake();

    $user = User::factory()->create(['credit_balance' => 20]);
    $otherUser = User::factory()->create(['credit_balance' => 20]);

    Http::fake([
        'https://generativelanguage.googleapis.com/v1beta/models?*' => Http::response(['models' => []], 200),
        'https://generativelanguage.googleapis.com/v1beta/models/*:generateContent*' => Http::response([
            'candidates' => [[
                'content' => ['parts' => [['text' => json_encode([
                    'character_name' => 'Raka',
                    'character_visual_summary' => 'Pria muda berjaket denim biru di kota hujan',
                    'tracks' => [
                        [
                            'position' => 1,
                            'title' => 'Rintik Pertama',
                            'styles' => 'warm acoustic pop ballad, piano, 78 bpm',
                            'mugen_prompt' => 'Melancholic acoustic pop song about first rain in the city',
                            'lyrics' => "[Verse 1]\nHujan turun perlahan\n[Chorus]\nKenangan kembali hadir",
                            'is_instrumental' => false,
                            'shots' => [
                                ['position' => 1, 'visual_prompt' => 'Raka walking under warm streetlamp', 'camera_motion' => 'zoom_in', 'lyric_cue' => 'Hujan turun', 'duration_seconds' => 6],
                                ['position' => 2, 'visual_prompt' => 'Close up coffee cup by window', 'camera_motion' => 'pan_left', 'lyric_cue' => 'Kenangan', 'duration_seconds' => 6],
                                ['position' => 3, 'visual_prompt' => 'City lights reflecting on asphalt', 'camera_motion' => 'tilt_up', 'lyric_cue' => 'Kembali', 'duration_seconds' => 6],
                                ['position' => 4, 'visual_prompt' => 'Smiling calmly at sunrise', 'camera_motion' => 'zoom_out', 'lyric_cue' => 'Hadir', 'duration_seconds' => 6],
                            ],
                        ],
                        [
                            'position' => 2,
                            'title' => 'Pelangi Usai Hujan',
                            'styles' => 'uplifting indie acoustic pop, warm guitar, 94 bpm',
                            'mugen_prompt' => 'Hopeful uplifting pop song after storm clears',
                            'lyrics' => "[Verse 1]\nLangit mulai cerah\n[Chorus]\nLangkah baru dimulai",
                            'is_instrumental' => false,
                            'shots' => [
                                ['position' => 1, 'visual_prompt' => 'Golden sunlight over wet street', 'camera_motion' => 'zoom_in', 'lyric_cue' => 'Langit cerah', 'duration_seconds' => 6],
                                ['position' => 2, 'visual_prompt' => 'Raka smiling on rooftop', 'camera_motion' => 'pan_right', 'lyric_cue' => 'Langkah baru', 'duration_seconds' => 6],
                                ['position' => 3, 'visual_prompt' => 'Warm breeze through trees', 'camera_motion' => 'static', 'lyric_cue' => 'Dimulai', 'duration_seconds' => 6],
                                ['position' => 4, 'visual_prompt' => 'Wide skyline sunset', 'camera_motion' => 'zoom_out', 'lyric_cue' => 'Harapan', 'duration_seconds' => 6],
                            ],
                        ],
                    ],
                ])]]],
            ]],
        ], 200),
    ]);

    app(ApiKeyService::class)->store($user, ApiKeyProvider::Gemini, [
        'api_key' => 'AIzaSyTestGeminiAlbumKey123456789',
    ]);

    $this->actingAs($user);

    $createRes = $this->postJson('/api/albums', [
        'title' => 'Album Hujan & Harapan',
        'theme_idea' => 'Kisah perjalanan hati melewati hujan hingga mentari pagi',
        'genre' => 'Acoustic Pop',
        'language_code' => 'id',
        'aspect_ratio' => '16:9',
        'track_count' => 2,
        'auto_plan' => true,
    ]);
    $createRes->assertCreated();
    $albumUuid = (string) $createRes->json('album.uuid');
    expect($createRes->json('album.tracks'))->toHaveCount(2);
    expect((string) $createRes->json('album.character_lock_summary'))->toContain('CHARACTER LOCK');

    // Paket Flow Extension
    $packetRes = $this->getJson("/api/albums/{$albumUuid}/flow-packet");
    $packetRes->assertOk()
        ->assertJsonPath('project_type', 'music_album');
    expect($packetRes->json('shots'))->toHaveCount(8);

    // Isolasi kepemilikan 403
    $this->actingAs($otherUser);
    $this->getJson("/api/albums/{$albumUuid}/status")->assertForbidden();
    $this->getJson("/api/albums/{$albumUuid}/flow-packet")->assertForbidden();

    // Upload audio WAV singkat ke 2 track dan kompilasi Album MP4 nyata via FFmpeg
    $this->actingAs($user);
    $album = MusicAlbum::query()->where('uuid', $albumUuid)->with('tracks')->firstOrFail();
    $wavBytes = makeSilenceWavBytes(1600);

    foreach ($album->tracks as $track) {
        $wavFile = UploadedFile::fake()->createWithContent("track_{$track->position}.wav", $wavBytes);
        $this->post("/api/album-tracks/{$track->uuid}/upload-audio", [
            'audio' => $wavFile,
            'duration_seconds' => 2,
        ])->assertOk();
    }

    $compileRes = $this->postJson("/api/albums/{$albumUuid}/compile");
    if ($compileRes->status() !== 200) {
        test()->fail('Compile failed ('.$compileRes->status().'): '.($compileRes->json('message') ?? $compileRes->content()));
    }
    $compileRes->assertOk();
    expect($compileRes->json('album.status'))->toBe('completed');
    expect($compileRes->json('album.compiled_url'))->not->toBeNull();
    expect($compileRes->json('album.compiled_chapters'))->toHaveCount(2);
    expect($compileRes->json('album.compiled_chapters.0.timestamp'))->toBe('00:00');
});

it('restricts admin music controls to admin users and syncs /api/v1/me quota', function () {
    $this->seed(DatabaseSeeder::class);

    $regular = User::factory()->create(['role' => UserRole::User]);
    $admin = User::factory()->create(['role' => UserRole::Admin]);

    $this->actingAs($regular);
    $this->postJson('/admin/music/settings', [
        'enabled' => true,
        'max_parallel' => 2,
        'credit_cost' => 2,
        'mugen_cost_per_generate_idr' => 1500,
        'free_trial' => false,
    ])->assertForbidden();

    $this->actingAs($admin);
    $this->get('/admin')->assertOk();

    $this->postJson('/admin/music/settings', [
        'api_key' => 'mgkey_admin_test_987654',
        'base_url' => 'https://mugen.dinogreen.id',
        'enabled' => true,
        'max_parallel' => 2,
        'credit_cost' => 3,
        'mugen_cost_per_generate_idr' => 1500,
        'free_trial' => true,
    ])->assertOk();

    Http::fake([
        'https://mugen.dinogreen.id/api/v1/me' => Http::response([
            'tier' => 'pro',
            'remaining_quota' => 450,
            'active_tasks' => 1,
        ], 200),
    ]);

    $quotaRes = $this->postJson('/admin/music/check-quota');
    $quotaRes->assertOk()
        ->assertJsonPath('quota.remaining_quota', 450)
        ->assertJsonPath('music_admin.settings.masked_api_key', 'mgkey_ad...7654');
});

it('downloads all completed music files as a ZIP archive and exposes drive backup status cleanly', function () {
    $this->seed(DatabaseSeeder::class);

    $user = User::factory()->create(['credit_balance' => 10]);
    $this->actingAs($user);

    $assetService = app(\App\Services\Studio\AssetService::class);
    $asset1 = $assetService->storeBytes(
        user: $user,
        bytes: str_repeat('ID3_FAKE_MP3_1_', 50),
        kind: \App\Enums\AssetKind::Audio,
        source: \App\Enums\AssetSource::Mugen,
        mime: 'audio/mpeg',
        extension: 'mp3',
        durationMs: 120000,
        meta: ['title' => 'Lagu Test Zip'],
    );
    $asset2 = $assetService->storeBytes(
        user: $user,
        bytes: str_repeat('ID3_FAKE_MP3_2_', 50),
        kind: \App\Enums\AssetKind::Audio,
        source: \App\Enums\AssetSource::Mugen,
        mime: 'audio/mpeg',
        extension: 'mp3',
        durationMs: 125000,
        meta: ['title' => 'Lagu Test Zip'],
    );

    $gen = MusicGeneration::query()->create([
        'uuid' => (string) \Illuminate\Support\Str::uuid(),
        'user_id' => $user->id,
        'mode' => 'prompt',
        'title' => 'Lagu Test Zip',
        'source' => 'manual',
        'status' => 'completed',
        'progress' => 100,
        'completed_at' => now(),
    ]);

    \App\Models\MusicFile::query()->create([
        'uuid' => (string) \Illuminate\Support\Str::uuid(),
        'music_generation_id' => $gen->id,
        'asset_id' => $asset1->id,
        'variant' => 1,
        'mugen_file_id' => 'mgf_zip_1',
        'duration_seconds' => 120,
    ]);
    \App\Models\MusicFile::query()->create([
        'uuid' => (string) \Illuminate\Support\Str::uuid(),
        'music_generation_id' => $gen->id,
        'asset_id' => $asset2->id,
        'variant' => 2,
        'mugen_file_id' => 'mgf_zip_2',
        'duration_seconds' => 125,
    ]);

    $this->get('/music')->assertOk();

    $zipRes = $this->get('/api/music/download-all-zip?scope=today');
    $zipRes->assertOk();
    expect(strtolower((string) $zipRes->headers->get('content-type')))->toContain('zip');
});

it('retries stuck downloading MuGen tasks automatically, selects partial Varian 1 immediately, and supports user retry-download', function () {
    $this->seed(DatabaseSeeder::class);
    app(MusicSettingsService::class)->save([
        'api_key' => 'mgkey_test_123456',
        'base_url' => 'https://mugen.dinogreen.id',
        'enabled' => true,
        'paused' => false,
    ]);

    $user = User::factory()->create(['credit_balance' => 10]);
    $other = User::factory()->create(['credit_balance' => 10]);

    $album = MusicAlbum::query()->create([
        'uuid' => (string) \Illuminate\Support\Str::uuid(),
        'user_id' => $user->id,
        'title' => 'Album Retry Download',
        'theme_idea' => 'Menguji pemulihan unduhan varian MuGen yang terputus di tengah jalan.',
        'genre' => 'Ambient',
        'track_count' => 2,
    ]);

    $track = MusicAlbumTrack::query()->create([
        'uuid' => (string) \Illuminate\Support\Str::uuid(),
        'music_album_id' => $album->id,
        'position' => 1,
        'title' => 'Track Pertama',
        'status' => 'music_generating',
    ]);

    // Simulate Varian #1 already saved as an asset while Varian #2 timed out and left generation in downloading (92%)
    $asset1 = app(\App\Services\Studio\AssetService::class)->storeBytes(
        user: $user,
        bytes: str_repeat('ID3_VAR1_', 80),
        kind: \App\Enums\AssetKind::Audio,
        source: \App\Enums\AssetSource::Mugen,
        mime: 'audio/mpeg',
        extension: 'mp3',
        durationMs: 180000,
    );

    $gen = MusicGeneration::query()->create([
        'uuid' => (string) \Illuminate\Support\Str::uuid(),
        'user_id' => $user->id,
        'album_track_id' => $track->id,
        'mode' => 'prompt',
        'title' => 'Track Pertama',
        'source' => 'album',
        'status' => 'downloading',
        'progress' => 92,
        'mugen_task_id' => 'task_stuck_92',
        'credit_cost' => 2,
        'submitted_at' => now()->subMinutes(5),
        'error_message' => 'Koneksi ke server download MuGen gagal: cURL error 28 timeout',
    ]);

    \App\Models\MusicFile::query()->create([
        'uuid' => (string) \Illuminate\Support\Str::uuid(),
        'music_generation_id' => $gen->id,
        'asset_id' => $asset1->id,
        'variant' => 1,
        'mugen_file_id' => 'mgf_var_1',
        'duration_seconds' => 180,
    ]);

    // Non-owner cannot trigger retry-download
    $this->actingAs($other)
        ->postJson("/api/music/generations/{$gen->uuid}/retry-download")
        ->assertForbidden();

    Http::fake([
        'https://mugen.dinogreen.id/api/v1/tasks/task_stuck_92' => Http::response([
            'status' => 'completed',
            'files' => [
                ['file_id' => 'mgf_var_1', 'duration_seconds' => 180],
                ['file_id' => 'mgf_var_2', 'duration_seconds' => 185],
            ],
        ], 200),
        'https://mugen.dinogreen.id/api/v1/download/mgf_var_2' => Http::response(str_repeat('ID3_VAR2_', 80), 200),
    ]);

    // Dispatcher tick must automatically pick up 'downloading' status and complete it
    $stats = app(MusicDispatcher::class)->tick(dispatchNew: false);
    expect($stats['polled'])->toBe(1)
        ->and($stats['completed'])->toBe(1);

    $gen->refresh();
    $track->refresh();
    expect($gen->status)->toBe('completed')
        ->and($gen->progress)->toBe(100)
        ->and($gen->error_message)->toBeNull()
        ->and($gen->files()->count())->toBe(2)
        ->and($track->selected_music_file_id)->not->toBeNull()
        ->and($track->status)->toBe('music_ready');

    // User endpoint retry-download also works cleanly
    $this->actingAs($user)
        ->postJson("/api/music/generations/{$gen->uuid}/retry-download")
        ->assertOk()
        ->assertJsonPath('downloaded_count', 2);
});

it('validates album genre and theme_idea cleanly with Indonesian messages instead of raw validation.max.string', function () {
    $user = User::factory()->create(['credit_balance' => 10]);

    // Accepts detailed style string (>80 chars, up to 255) cleanly
    $longGenre = 'warm acoustic piano, gentle strings, heartfelt Indonesian pop ballad, emotional vocal, 76 bpm';
    $this->actingAs($user)
        ->postJson('/api/albums', [
            'title' => 'Album Panjang Tapi Valid',
            'theme_idea' => 'Kisah perjalanan sunyi melewati senja hingga fajar dengan alunan lembut.',
            'genre' => $longGenre,
            'track_count' => 3,
            'auto_plan' => false,
        ])
        ->assertCreated()
        ->assertJsonPath('album.genre', $longGenre);

    // Rejecting >200 chars title returns Indonesian message instead of 'validation.max.string'
    $failRes = $this->actingAs($user)
        ->postJson('/api/albums', [
            'title' => str_repeat('A', 205),
            'theme_idea' => 'Tema yang cukup panjang dan valid.',
            'track_count' => 3,
            'auto_plan' => false,
        ])
        ->assertStatus(422);

    $msg = (string) $failRes->json('message');
    expect($msg)->not->toContain('validation.max.string')
        ->and($msg)->toContain('maksimal 200 karakter');
});

it('generates album track clip images using the user stored Cloudflare API key', function () {
    $this->seed(DatabaseSeeder::class);

    $user = User::factory()->create(['credit_balance' => 10]);

    $im = imagecreatetruecolor(64, 64);
    ob_start();
    imagepng($im);
    $pngBytes = (string) ob_get_clean();
    imagedestroy($im);

    Http::fake([
        'https://api.cloudflare.com/client/v4/accounts/*/ai/run/*' => Http::response([
            'success' => true,
            'result' => [
                'image' => base64_encode((string) $pngBytes),
            ],
        ], 200),
    ]);

    app(ApiKeyService::class)->store($user, ApiKeyProvider::Cloudflare, [
        'account_id' => '1234567890abcdef1234567890abcdef',
        'api_token' => 'cfut_test_album_token_1234',
        'label' => 'Slot #1',
    ]);

    $album = MusicAlbum::query()->create([
        'uuid' => (string) \Illuminate\Support\Str::uuid(),
        'user_id' => $user->id,
        'title' => 'Serenity Beyond',
        'theme_idea' => 'Peaceful nature landscapes at dawn.',
        'genre' => 'Ambient',
        'aspect_ratio' => '16:9',
        'track_count' => 2,
    ]);

    $track = MusicAlbumTrack::query()->create([
        'uuid' => (string) \Illuminate\Support\Str::uuid(),
        'music_album_id' => $album->id,
        'position' => 1,
        'title' => 'Awakening Horizons',
        'status' => 'music_ready',
        'video_clips' => [
            ['position' => 1, 'visual_prompt' => 'Golden sunrise over misty lake', 'camera_motion' => 'zoom_in', 'duration_seconds' => 8],
        ],
    ]);

    $res = $this->actingAs($user)
        ->postJson("/api/album-tracks/{$track->uuid}/generate-images");

    if ($res->status() !== 200) {
        test()->fail('generate-images returned '.$res->status().': '.($res->json('message') ?? $res->content()));
    }
    $res->assertOk();

    $track->refresh();
    expect($track->video_clips[0]['image_asset_id'] ?? null)->not->toBeNull()
        ->and($res->json('album.tracks.0.video_clips.0.image_url'))->not->toBeNull();
});

it('supports 8 shots per track, renders smooth anti-jitter Ken Burns + xfade MP4 from multiple images, and exposes loop prefill UUIDs', function () {
    $this->seed(DatabaseSeeder::class);

    $user = User::factory()->create(['credit_balance' => 10]);

    $albumRes = $this->actingAs($user)
        ->postJson('/api/albums', [
            'title' => 'Album 8 Shot Halus',
            'theme_idea' => 'Pemandangan alam tenang dengan pergerakan kamera super halus.',
            'genre' => 'Ambient',
            'track_count' => 2,
            'shots_per_track' => 8,
            'auto_plan' => false,
        ])
        ->assertCreated()
        ->assertJsonPath('album.shots_per_track', 8);

    $albumUuid = (string) $albumRes->json('album.uuid');
    $album = MusicAlbum::query()->where('uuid', $albumUuid)->firstOrFail();

    $assetService = app(\App\Services\Studio\AssetService::class);

    // Create 2 real PNG shot images + 1 real WAV audio to exercise 4x supersampled zoompan + xfade
    $imgIds = [];
    for ($i = 0; $i < 2; $i++) {
        $im = imagecreatetruecolor(320, 180);
        $col = imagecolorallocate($im, 30 + $i * 80, 90, 160);
        imagefilledrectangle($im, 0, 0, 320, 180, $col);
        ob_start();
        imagepng($im);
        $png = (string) ob_get_clean();
        imagedestroy($im);

        $imgAsset = $assetService->storeBytes(
            user: $user,
            bytes: $png,
            kind: \App\Enums\AssetKind::Image,
            source: \App\Enums\AssetSource::Cloudflare,
            mime: 'image/png',
            extension: 'png',
            width: 320,
            height: 180,
        );
        $imgIds[] = $imgAsset->id;
    }

    $track = MusicAlbumTrack::query()->create([
        'uuid' => (string) \Illuminate\Support\Str::uuid(),
        'music_album_id' => $album->id,
        'position' => 1,
        'title' => 'Smooth Horizon',
        'status' => 'planned',
        'video_clips' => [
            ['position' => 1, 'visual_prompt' => 'Shot 1', 'camera_motion' => 'zoom_in', 'image_asset_id' => $imgIds[0], 'duration_seconds' => 5],
            ['position' => 2, 'visual_prompt' => 'Shot 2', 'camera_motion' => 'pan_right', 'image_asset_id' => $imgIds[1], 'duration_seconds' => 5],
        ],
    ]);

    $wavFile = UploadedFile::fake()->createWithContent('smooth.wav', makeSilenceWavBytes(5000));
    $this->actingAs($user)->post("/api/album-tracks/{$track->uuid}/upload-audio", [
        'audio' => $wavFile,
        'duration_seconds' => 5,
    ])->assertOk();

    $renderRes = $this->actingAs($user)
        ->postJson("/api/album-tracks/{$track->uuid}/render-mv")
        ->assertOk();

    expect($renderRes->json('album.tracks.0.rendered_mv_url'))->not->toBeNull()
        ->and($renderRes->json('album.tracks.0.selected_audio_asset_uuid'))->not->toBeNull()
        ->and($renderRes->json('album.tracks.0.first_visual_asset_uuid'))->not->toBeNull();
});

it('generates YouTube SEO titles/description/tags and Cloudflare thumbnails for both Full Album and Single MV tracks', function () {
    $this->seed(DatabaseSeeder::class);

    $owner = User::factory()->create(['credit_balance' => 10]);
    $other = User::factory()->create(['credit_balance' => 10]);

    $im = imagecreatetruecolor(64, 64);
    ob_start();
    imagepng($im);
    $pngBytes = (string) ob_get_clean();
    imagedestroy($im);

    Http::fake([
        'https://generativelanguage.googleapis.com/v1beta/models?*' => Http::response(['models' => []], 200),
        'https://generativelanguage.googleapis.com/v1beta/models/*:generateContent*' => Http::response([
            'candidates' => [[
                'content' => ['parts' => [[
                    'text' => json_encode([
                        'titles' => [
                            'Raindrop Rhythm — Lo-Fi Study & Chill Beats Album',
                            '20 Menit Musik Hujan Lo-Fi Untuk Fokus Belajar & Kerja',
                            'Cozy Rainy Cafe Lofi Beats — Full Album Mix',
                        ],
                        'description' => 'Nikmati alunan lo-fi hangat ditemani rintik hujan untuk menemani belajar, bekerja, atau bersantai. Jangan lupa like & subscribe!',
                        'tags' => ['lofi', 'study beats', 'rainy day music', 'chillhop', 'musik belajar'],
                        'hashtags' => ['#LofiBeats', '#StudyMusic', '#Chillhop'],
                        'thumbnail_prompt' => 'Cozy anime illustrator in beige sweater looking at rainy city window, warm cafe lights, 8k',
                    ]),
                ]]],
            ]],
        ], 200),
        'https://api.cloudflare.com/client/v4/accounts/*/ai/run/*' => Http::response([
            'success' => true,
            'result' => ['image' => base64_encode($pngBytes)],
        ], 200),
    ]);

    app(ApiKeyService::class)->store($owner, ApiKeyProvider::Gemini, ['api_key' => 'AIzaAlbumSeoGeminiKey001']);
    app(ApiKeyService::class)->store($owner, ApiKeyProvider::Cloudflare, [
        'account_id' => '1234567890abcdef1234567890abcdef',
        'api_token' => 'cfut_album_seo_token_1234',
    ]);

    $album = MusicAlbum::query()->create([
        'uuid' => (string) \Illuminate\Support\Str::uuid(),
        'user_id' => $owner->id,
        'title' => 'Rainy Cafe Sessions',
        'theme_idea' => 'Lo-fi chill beats in a cozy rainy cafe.',
        'genre' => 'Lo-Fi Chillhop',
        'language_code' => 'id',
        'aspect_ratio' => '16:9',
        'track_count' => 2,
    ]);

    $track = MusicAlbumTrack::query()->create([
        'uuid' => (string) \Illuminate\Support\Str::uuid(),
        'music_album_id' => $album->id,
        'position' => 1,
        'title' => 'Raindrop Rhythm',
        'styles' => 'lofi hip hop, vinyl crackle, mellow piano',
        'status' => 'planned',
    ]);

    // Cross-user isolation
    $this->actingAs($other)->postJson("/api/albums/{$album->uuid}/seo")->assertForbidden();
    $this->actingAs($other)->postJson("/api/album-tracks/{$track->uuid}/thumbnail")->assertForbidden();

    // Album SEO + Album Thumbnail
    $seoRes = $this->actingAs($owner)->postJson("/api/albums/{$album->uuid}/seo")->assertOk();
    expect($seoRes->json('album.seo_package.titles'))->toHaveCount(3)
        ->and($seoRes->json('album.seo_package.tags'))->toContain('lofi')
        ->and($seoRes->json('album.seo_package.hashtags'))->toContain('#LofiBeats');

    $thumbRes = $this->actingAs($owner)->postJson("/api/albums/{$album->uuid}/thumbnail")->assertOk();
    expect($thumbRes->json('album.thumbnail_url'))->not->toBeNull();

    // Single Track SEO + Thumbnail
    $tSeoRes = $this->actingAs($owner)->postJson("/api/album-tracks/{$track->uuid}/seo")->assertOk();
    expect($tSeoRes->json('album.tracks.0.seo_package.titles'))->toHaveCount(3);

    $tThumbRes = $this->actingAs($owner)->postJson("/api/album-tracks/{$track->uuid}/thumbnail")->assertOk();
    expect($tThumbRes->json('album.tracks.0.thumbnail_url'))->not->toBeNull();
});

it('auto-increments duplicate album titles to Vol. 2 and forbids repeating track titles from previous albums', function () {
    $user = User::factory()->create(['credit_balance' => 10]);

    Http::fake([
        'https://generativelanguage.googleapis.com/v1beta/models?*' => Http::response(['models' => []], 200),
        'https://generativelanguage.googleapis.com/v1beta/models/*:generateContent*' => function ($req) {
            $body = json_encode($req->data());
            // Verify previous track title is included in prompt exclusion list
            expect($body)->toContain('Raindrop Rhythm');

            return Http::response([
                'candidates' => [[
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'character_name' => 'Kenji',
                            'character_visual_summary' => 'Nocturnal illustrator in olive hoodie inside Kyoto bookshop',
                            'tracks' => [
                                [
                                    'position' => 1,
                                    // Intentionally collide with previous album track to test hard fallback deduplication
                                    'title' => 'Raindrop Rhythm',
                                    'styles' => 'lofi chillhop, mellow piano, 76 bpm',
                                    'mugen_prompt' => 'Warm lo-fi chillhop beats',
                                    'lyrics' => '',
                                    'is_instrumental' => true,
                                    'shots' => [
                                        ['position' => 1, 'visual_prompt' => 'Shot 1', 'camera_motion' => 'zoom_in', 'lyric_cue' => 'Intro', 'duration_seconds' => 6],
                                        ['position' => 2, 'visual_prompt' => 'Shot 2', 'camera_motion' => 'pan_left', 'lyric_cue' => 'Verse', 'duration_seconds' => 6],
                                        ['position' => 3, 'visual_prompt' => 'Shot 3', 'camera_motion' => 'zoom_out', 'lyric_cue' => 'Bridge', 'duration_seconds' => 6],
                                        ['position' => 4, 'visual_prompt' => 'Shot 4', 'camera_motion' => 'static', 'lyric_cue' => 'Outro', 'duration_seconds' => 6],
                                    ],
                                ],
                                [
                                    'position' => 2,
                                    'title' => 'Kyoto Tea Mist',
                                    'styles' => 'lofi rhodes jazz, 78 bpm',
                                    'mugen_prompt' => 'Warm rhodes jazz',
                                    'lyrics' => '',
                                    'is_instrumental' => true,
                                    'shots' => [
                                        ['position' => 1, 'visual_prompt' => 'Shot 1', 'camera_motion' => 'zoom_in', 'lyric_cue' => 'Intro', 'duration_seconds' => 6],
                                        ['position' => 2, 'visual_prompt' => 'Shot 2', 'camera_motion' => 'pan_right', 'lyric_cue' => 'Verse', 'duration_seconds' => 6],
                                        ['position' => 3, 'visual_prompt' => 'Shot 3', 'camera_motion' => 'zoom_out', 'lyric_cue' => 'Bridge', 'duration_seconds' => 6],
                                        ['position' => 4, 'visual_prompt' => 'Shot 4', 'camera_motion' => 'static', 'lyric_cue' => 'Outro', 'duration_seconds' => 6],
                                    ],
                                ],
                            ],
                        ]),
                    ]]],
                ]],
            ], 200);
        },
    ]);

    app(ApiKeyService::class)->store($user, ApiKeyProvider::Gemini, ['api_key' => 'AIzaDedupeTestKey001']);

    $first = MusicAlbum::query()->create([
        'uuid' => (string) \Illuminate\Support\Str::uuid(),
        'user_id' => $user->id,
        'title' => 'Midnight Rainy Study Sessions',
        'theme_idea' => 'Cozy cafe lo-fi study beats.',
        'genre' => 'Lo-Fi Chillhop',
        'language_code' => 'en',
        'aspect_ratio' => '16:9',
        'track_count' => 2,
    ]);
    MusicAlbumTrack::query()->create([
        'uuid' => (string) \Illuminate\Support\Str::uuid(),
        'music_album_id' => $first->id,
        'position' => 1,
        'title' => 'Raindrop Rhythm',
        'status' => 'planned',
    ]);

    // Creating an album with the exact same title automatically bumps to Vol. 2 and deduplicates colliding tracks
    $res = $this->actingAs($user)
        ->postJson('/api/albums', [
            'title' => 'Midnight Rainy Study Sessions',
            'theme_idea' => 'Fresh Kyoto bookshop rain lo-fi study beats.',
            'genre' => 'Lo-Fi Chillhop',
            'language_code' => 'en',
            'track_count' => 2,
            'auto_plan' => true,
        ])
        ->assertCreated();

    expect($res->json('album.title'))->toBe('Midnight Rainy Study Sessions — Vol. 2')
        ->and($res->json('album.tracks.0.title'))->not->toBe('Raindrop Rhythm')
        ->and($res->json('album.tracks.0.title'))->toContain('Raindrop Rhythm (')
        ->and($res->json('album.tracks.1.title'))->toBe('Kyoto Tea Mist');
});

it('creates audio-only playlist albums with shots_per_track=0 and up to 30 tracks for Looping Studio', function () {
    $this->seed(DatabaseSeeder::class);
    $user = User::factory()->create();

    Http::fake([
        'https://generativelanguage.googleapis.com/v1beta/models?*' => Http::response(['models' => []], 200),
        'https://generativelanguage.googleapis.com/v1beta/models/*:generateContent*' => function ($request) {
            $body = $request->data();
            $requiredTrackFields = $body['generationConfig']['responseSchema']['properties']['tracks']['items']['required'] ?? [];
            expect($requiredTrackFields)->not->toContain('shots');

            $tracks = [];
            for ($i = 1; $i <= 25; $i++) {
                $tracks[] = [
                    'position' => $i,
                    'title' => "Velvet Saxophone Breeze #{$i}",
                    'styles' => 'smooth jazz saxophone, piano lounge, 74 bpm',
                    'mugen_prompt' => "Instrumental luxury hotel lobby smooth jazz saxophone track {$i}",
                    'lyrics' => '',
                    'is_instrumental' => true,
                ];
            }

            return Http::response([
                'candidates' => [[
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'character_name' => 'Lounge Curator',
                            'character_visual_summary' => 'Luxury hotel lobby twilight jazz atmosphere',
                            'tracks' => $tracks,
                        ]),
                    ]]],
                ]],
            ], 200);
        },
    ]);

    app(ApiKeyService::class)->store($user, ApiKeyProvider::Gemini, ['api_key' => 'AIzaPlaylistModeKey01']);

    $res = $this->actingAs($user)
        ->postJson('/api/albums', [
            'title' => 'Velvet Midnight Lounge — Saxophone & Piano',
            'theme_idea' => 'Luxury five-star hotel lobby smooth jazz saxophone playlist.',
            'genre' => 'Smooth Jazz Saxophone',
            'language_code' => 'en',
            'track_count' => 25,
            'shots_per_track' => 0,
            'auto_plan' => true,
        ])
        ->assertCreated();

    expect($res->json('album.shots_per_track'))->toBe(0)
        ->and($res->json('album.track_count'))->toBe(25)
        ->and($res->json('album.tracks'))->toHaveCount(25)
        ->and($res->json('album.tracks.0.video_clips'))->toBe([]);
});

it('exempts admins from 2GB asset storage failure and keeps MuGen queue moving if a non-admin hits storage limit', function () {
    $this->seed(DatabaseSeeder::class);

    $settings = app(MusicSettingsService::class);
    $settings->save([
        'api_key' => 'mgkey_resilient_queue',
        'base_url' => 'https://mugen.dinogreen.id',
        'enabled' => true,
        'paused' => false,
        'max_parallel' => 2,
        'credit_cost' => 1,
        'mugen_cost_per_generate_idr' => 1500,
        'free_trial' => false,
    ]);

    $fakeMp3 = str_repeat('ID3_FAKE_MP3_PAYLOAD_', 60);
    Http::fake([
        'https://mugen.dinogreen.id/api/v1/tasks/task_full_user' => Http::response([
            'status' => 'ready',
            'progress' => 100,
            'files' => [['file_id' => 'file_full_1', 'duration_seconds' => 60]],
        ], 200),
        'https://mugen.dinogreen.id/api/v1/download/*' => Http::response($fakeMp3, 200, ['Content-Type' => 'audio/mpeg']),
        'https://mugen.dinogreen.id/api/v1/generate' => Http::response(['task_id' => 'task_next_ok'], 200),
    ]);

    // 1) Admin past 2 GB can still store bytes without throwing InvalidArgumentException
    $admin = User::factory()->create([
        'role' => App\Enums\UserRole::Admin,
        'storage_used_bytes' => 2 * 1024 * 1024 * 1024 + 1000,
    ]);
    $asset = app(App\Services\Studio\AssetService::class)->storeBytes(
        $admin,
        'ADMIN_AUDIO_DATA',
        App\Enums\AssetKind::Audio,
        App\Enums\AssetSource::Mugen,
        'audio/mpeg',
        'mp3',
    );
    expect($asset->id)->toBeGreaterThan(0);

    // 2) Regular user at 2 GB storage cap fails ONLY that generation gracefully and still submits the next queued job
    $regular = User::factory()->create([
        'credit_balance' => 5,
        'storage_used_bytes' => 2 * 1024 * 1024 * 1024,
    ]);

    $genFull = MusicGeneration::query()->create([
        'uuid' => (string) \Illuminate\Support\Str::uuid(),
        'user_id' => $regular->id,
        'mode' => 'prompt',
        'title' => 'Blocked Track',
        'prompt' => 'Calm jazz',
        'status' => 'processing',
        'mugen_task_id' => 'task_full_user',
        'credit_cost' => 1,
        'submitted_at' => now(),
    ]);
    $genQueued = MusicGeneration::query()->create([
        'uuid' => (string) \Illuminate\Support\Str::uuid(),
        'user_id' => $regular->id,
        'mode' => 'prompt',
        'title' => 'Next Track In Queue',
        'prompt' => 'Soft piano',
        'status' => 'queued',
        'credit_cost' => 1,
    ]);

    $stats = app(MusicDispatcher::class)->tick();
    expect($stats['failed'])->toBe(1)
        ->and($stats['submitted'])->toBe(1)
        ->and($genFull->fresh()->status)->toBe('failed')
        ->and($genFull->fresh()->refunded_at)->not->toBeNull()
        ->and($genQueued->fresh()->status)->toBe('pending');
});
