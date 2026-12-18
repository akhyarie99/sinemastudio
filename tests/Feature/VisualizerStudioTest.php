<?php

declare(strict_types=1);

use App\Enums\ApiKeyProvider;
use App\Enums\AssetKind;
use App\Enums\AssetSource;
use App\Enums\ProjectType;
use App\Models\MusicFile;
use App\Models\MusicGeneration;
use App\Models\Project;
use App\Models\User;
use App\Models\UserDriveConnection;
use App\Services\Keys\ApiKeyService;
use App\Services\Studio\AssetService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

it('supports Visualizer project creation, Studio VO handoff, uploads, state persistence, and Gemini Auto-Sync', function () {
    $this->seed(DatabaseSeeder::class);

    Http::fake([
        'https://generativelanguage.googleapis.com/v1beta/models?*' => Http::response(['models' => []], 200),
        'https://generativelanguage.googleapis.com/v1beta/models/*:generateContent*' => Http::response([
            'candidates' => [[
                'content' => ['parts' => [[
                    'text' => json_encode([
                        ['n' => 1, 'start' => '00:01.2'],
                        ['n' => 2, 'start' => '00:04.8'],
                    ]),
                ]]],
            ]],
        ], 200),
    ]);

    $owner = User::factory()->create(['credit_balance' => 4]);
    $otherUser = User::factory()->create(['credit_balance' => 4]);
    app(ApiKeyService::class)->store($owner, ApiKeyProvider::Gemini, ['api_key' => 'AIzaVisualizerKey0000001']);

    // Create a Studio VO source project with audio and script
    $voProject = Project::query()->create([
        'user_id' => $owner->id,
        'type' => 'voice',
        'title' => 'Dongeng Malam',
        'language_code' => 'id',
        'duration_minutes' => 2.0,
    ]);
    $audioAsset = app(AssetService::class)->storeBytes(
        user: $owner,
        bytes: "RIFF\x24\x00\x00\x00WAVE",
        kind: AssetKind::Audio,
        source: AssetSource::Tts,
        mime: 'audio/wav',
        extension: 'wav',
        project: $voProject,
        durationMs: 12000,
    );
    $voProject->forceFill([
        'render_settings' => [
            'voice_script' => "Baris pertama cerita.\nBaris kedua cerita.",
            'voice_audio_asset_uuid' => $audioAsset->uuid,
            'voice_audio_duration_ms' => 12000,
        ],
    ])->save();

    // Create Visualizer project via handoff from Studio VO
    $res = $this->actingAs($owner)
        ->postJson('/api/projects', [
            'type' => 'visualizer',
            'source_project_uuid' => $voProject->uuid,
        ])
        ->assertCreated();

    $uuid = (string) $res->json('project.uuid');
    $viz = Project::query()->where('uuid', $uuid)->firstOrFail();

    expect($viz->type->value)->toBe('visualizer')
        ->and($viz->render_settings['visualizer_audio_asset_uuid'] ?? null)->toBe($audioAsset->uuid)
        ->and($viz->render_settings['visualizer_state']['lyr'] ?? '')->toContain('Baris pertama cerita.');

    $this->actingAs($owner)->get("/visualizer/{$uuid}")->assertOk();
    $this->actingAs($otherUser)->get("/visualizer/{$uuid}")->assertForbidden();

    // Save visualizer state
    $this->actingAs($owner)
        ->putJson("/api/projects/{$uuid}/visualizer/state", [
            'title' => 'Visualizer Dongeng HD',
            'aspect_ratio' => '9:16',
            'state' => ['style' => 'circle', 'lyr' => "[00:01.00] Baris satu\n[00:04.00] Baris dua"],
        ])
        ->assertOk()
        ->assertJsonPath('title', 'Visualizer Dongeng HD');

    // Upload image background media and PNG logo
    $this->actingAs($owner)
        ->post("/api/projects/{$uuid}/visualizer/media", [
            'file' => UploadedFile::fake()->image('bg.png', 16, 16),
        ])
        ->assertCreated()
        ->assertJsonPath('is_video', false);

    $this->actingAs($owner)
        ->post("/api/projects/{$uuid}/visualizer/logo", [
            'logo' => UploadedFile::fake()->image('logo.png', 16, 16),
        ])
        ->assertCreated();

    // Gemini Auto-Sync via server KeyPool
    $this->actingAs($owner)
        ->postJson("/api/projects/{$uuid}/visualizer/sync", [
            'audio_base64' => base64_encode('RIFFWAVE'),
            'mode' => 'align',
            'language' => 'Indonesian',
            'lines' => ['Baris pertama cerita.', 'Baris kedua cerita.'],
        ])
        ->assertOk()
        ->assertJsonCount(2, 'items')
        ->assertJsonPath('items.0.start', '00:01.2');
});

it('fetches Surah list and Arabic + translation Ayah ranges for Murotal Visualizer mode', function () {
    $user = User::factory()->create(['credit_balance' => 4]);

    Http::fake([
        'https://api.alquran.cloud/v1/surah' => Http::response([
            'data' => [
                ['number' => 1, 'name' => 'سُورَةُ ٱلْفَاتِحَةِ', 'englishName' => 'Al-Faatiha', 'numberOfAyahs' => 7],
                ['number' => 2, 'name' => 'سُورَةُ البَقَرَةِ', 'englishName' => 'Al-Baqara', 'numberOfAyahs' => 286],
            ],
        ], 200),
        'https://api.alquran.cloud/v1/surah/2/editions/quran-uthmani,en.sahih' => Http::response([
            'data' => [
                [
                    'name' => 'سُورَةُ البَقَرَةِ',
                    'englishName' => 'Al-Baqara',
                    'ayahs' => [
                        ['numberInSurah' => 6, 'text' => 'إِنَّ الَّذِينَ كَفَرُوا سَوَاءٌ عَلَيْهِمْ أَأَنذَرْتَهُمْ أَمْ لَمْ تُنذِرْهُمْ'],
                        ['numberInSurah' => 7, 'text' => 'خَتَمَ اللَّهُ عَلَىٰ قُلُوبِهِمْ وَعَلَىٰ أَبْصَارِهِمْ غِشَاوَةٌ'],
                    ],
                ],
                [
                    'ayahs' => [
                        ['numberInSurah' => 6, 'text' => 'Whether you warn them or do not warn them'],
                        ['numberInSurah' => 7, 'text' => 'Allah has set a seal upon their hearts and over their vision is a veil'],
                    ],
                ],
            ],
        ], 200),
    ]);

    $this->actingAs($user)
        ->getJson('/api/visualizer/quran/surahs')
        ->assertOk()
        ->assertJsonCount(2, 'surahs')
        ->assertJsonPath('surahs.1.name_en', 'Al-Baqara');

    $ayahRes = $this->actingAs($user)
        ->postJson('/api/visualizer/quran/ayahs', [
            'surah' => 2,
            'from' => 6,
            'to' => 7,
            'lang' => 'en',
        ])
        ->assertOk()
        ->assertJsonPath('surah_english', 'SURAH AL-BAQARA')
        ->assertJsonPath('count', 2);

    expect((string) $ayahRes->json('lines_text'))
        ->toContain('أَمْ لَمْ تُنذِرْهُمْ | Whether you warn them or do not warn them')
        ->toContain('غِشَاوَةٌ | Allah has set a seal');
});

it('lists generated MuGen tracks and VO audio on Visualizer and selects them without re-uploading', function () {
    $owner = User::factory()->create(['credit_balance' => 10]);
    $other = User::factory()->create(['credit_balance' => 10]);

    $vizProject = Project::query()->create([
        'user_id' => $owner->id,
        'type' => ProjectType::Visualizer,
        'title' => 'Visualizer Lagu AI',
        'aspect_ratio' => '16:9',
    ]);

    $assetService = app(AssetService::class);
    $mp3Asset = $assetService->storeBytes(
        user: $owner,
        bytes: str_repeat('ID3', 120),
        kind: AssetKind::Audio,
        source: AssetSource::Mugen,
        mime: 'audio/mpeg',
        extension: 'mp3',
        durationMs: 145000,
    );
    $gen = MusicGeneration::query()->create([
        'user_id' => $owner->id,
        'mode' => 'prompt',
        'title' => 'Candlelit Spa Breeze',
        'source' => 'single',
        'status' => 'completed',
        'progress' => 100,
    ]);
    MusicFile::query()->create([
        'music_generation_id' => $gen->id,
        'asset_id' => $mp3Asset->id,
        'variant' => 1,
        'mugen_file_id' => 'mugen-viz-1',
        'duration_seconds' => 145,
    ]);

    $otherAudio = $assetService->storeBytes(
        user: $other,
        bytes: str_repeat('ID3', 80),
        kind: AssetKind::Audio,
        source: AssetSource::Mugen,
        mime: 'audio/mpeg',
        extension: 'mp3',
    );

    $this->actingAs($owner)
        ->get("/visualizer/{$vizProject->uuid}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('generated_audios', 1)
            ->where('generated_audios.0.asset_uuid', $mp3Asset->uuid)
            ->where('generated_audios.0.label', 'Candlelit Spa Breeze (V1)'));

    $storageBefore = $owner->fresh()->storage_used_bytes;

    // Cross-user asset is rejected
    $this->actingAs($owner)
        ->postJson("/api/projects/{$vizProject->uuid}/visualizer/select-audio", [
            'asset_uuid' => $otherAudio->uuid,
        ])
        ->assertNotFound();

    // Selecting own generated track attaches it directly without consuming extra VPS bytes
    $selRes = $this->actingAs($owner)
        ->postJson("/api/projects/{$vizProject->uuid}/visualizer/select-audio", [
            'asset_uuid' => $mp3Asset->uuid,
            'name' => 'Candlelit Spa Breeze (V1)',
        ])
        ->assertOk()
        ->assertJsonPath('asset_uuid', $mp3Asset->uuid)
        ->assertJsonPath('name', 'Candlelit Spa Breeze (V1)')
        ->assertJsonPath('duration_ms', 145000);

    expect($owner->fresh()->storage_used_bytes)->toBe($storageBefore)
        ->and((string) $selRes->json('url'))->toContain('/assets/'.$mp3Asset->uuid.'/download')
        ->and($vizProject->fresh()->render_settings['visualizer_audio_asset_uuid'] ?? null)->toBe($mp3Asset->uuid);

    // Drive-archived generated audio automatically restores when selected
    config([
        'services.google.client_id' => 'test-client-id',
        'services.google.client_secret' => 'test-client-secret',
    ]);
    UserDriveConnection::query()->create([
        'user_id' => $owner->id,
        'drive_email' => 'creator@gmail.com',
        'refresh_token_encrypted' => Crypt::encryptString('fake-refresh'),
        'auto_backup' => false,
        'retention_days' => 7,
    ]);
    $archivedAsset = $assetService->storeBytes(
        user: $owner,
        bytes: str_repeat('ID3', 50),
        kind: AssetKind::Audio,
        source: AssetSource::Mugen,
        mime: 'audio/mpeg',
        extension: 'mp3',
        durationMs: 90000,
    );
    $archivedAsset->forceFill([
        'drive_file_id' => 'drv-viz-archived',
        'drive_web_url' => 'https://drive.google.com/file/d/drv-viz-archived/view',
        'purged_from_vps_at' => now(),
    ])->save();
    \Illuminate\Support\Facades\Storage::disk($archivedAsset->disk)->delete($archivedAsset->path);

    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'tok', 'expires_in' => 3600], 200),
        'https://www.googleapis.com/drive/v3/files/drv-viz-archived*' => Http::response('RESTORED_MP3_BYTES', 200),
    ]);

    $this->actingAs($owner)
        ->postJson("/api/projects/{$vizProject->uuid}/visualizer/select-audio", [
            'asset_uuid' => $archivedAsset->uuid,
        ])
        ->assertOk()
        ->assertJsonPath('asset_uuid', $archivedAsset->uuid);

    expect($archivedAsset->fresh()->isArchivedToDrive())->toBeFalse()
        ->and(\Illuminate\Support\Facades\Storage::disk($archivedAsset->disk)->get($archivedAsset->path))->toBe('RESTORED_MP3_BYTES');
});
