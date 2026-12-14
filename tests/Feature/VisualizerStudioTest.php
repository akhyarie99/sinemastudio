<?php

declare(strict_types=1);

use App\Enums\ApiKeyProvider;
use App\Enums\AssetKind;
use App\Enums\AssetSource;
use App\Models\Project;
use App\Models\User;
use App\Services\Keys\ApiKeyService;
use App\Services\Studio\AssetService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Http\UploadedFile;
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
