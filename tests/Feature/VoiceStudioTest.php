<?php

declare(strict_types=1);

use App\Enums\ApiKeyProvider;
use App\Models\Project;
use App\Models\User;
use App\Models\Voice;
use App\Services\Keys\ApiKeyService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Http;

it('runs full Voice-Only Studio flow for 10 minute story and blocks cross-user access', function () {
    $this->seed(DatabaseSeeder::class);

    Http::fake([
        'https://generativelanguage.googleapis.com/v1beta/models?*' => Http::response(['models' => []], 200),
        'https://generativelanguage.googleapis.com/v1beta/models/*:generateContent*' => function ($request) {
            $body = $request->data();
            $modalities = $body['generationConfig']['responseModalities'] ?? [];
            if (in_array('AUDIO', $modalities, true)) {
                $pcm = str_repeat("\x00\x01", 24000); // 1 second mono 24kHz PCM

                return Http::response([
                    'candidates' => [[
                        'content' => ['parts' => [['inlineData' => [
                            'mimeType' => 'audio/L16',
                            'data' => base64_encode($pcm),
                        ]]]],
                    ]],
                ], 200);
            }

            return Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => json_encode([
                        'title' => 'Petualangan Kiko dan Kucing Kecil',
                        'narration' => str_repeat('Pada suatu pagi yang cerah, Kiko berjalan menyusuri taman kota sambil bernyanyi riang. ', 16),
                    ])]]],
                ]],
            ], 200);
        },
    ]);

    $owner = User::factory()->create(['credit_balance' => 4]);
    $otherUser = User::factory()->create(['credit_balance' => 4]);
    app(ApiKeyService::class)->store($owner, ApiKeyProvider::Gemini, ['api_key' => 'AIzaVoiceStudioKey000001']);

    $createRes = $this->actingAs($owner)
        ->postJson('/api/projects', [
            'type' => 'voice',
            'topic' => 'Dongeng anak sebelum tidur tentang Kiko',
            'language_code' => 'id',
            'duration_minutes' => 10,
        ])
        ->assertCreated();

    $uuid = $createRes->json('project.uuid');
    $project = Project::query()->where('uuid', $uuid)->firstOrFail();

    expect($project->type->value)->toBe('voice')
        ->and((float) $project->duration_minutes)->toBe(10.0);

    $this->actingAs($owner)->get("/voice/{$uuid}")->assertOk();
    $this->actingAs($otherUser)->get("/voice/{$uuid}")->assertForbidden();

    $scriptJob = $this->actingAs($owner)
        ->postJson("/api/projects/{$uuid}/voice/script", [
            'idea' => 'Kisah persahabatan anak kecil dan seekor burung hantu bijaksana di hutan senja.',
            'duration_minutes' => 10,
            'tone' => 'Dongeng Anak',
        ])
        ->assertAccepted();

    $this->actingAs($owner)
        ->getJson('/api/jobs/'.$scriptJob->json('job.uuid'))
        ->assertOk()
        ->assertJsonPath('status', 'succeeded');

    $project->refresh();
    expect($project->title)->toBe('Petualangan Kiko dan Kucing Kecil')
        ->and($project->render_settings['voice_script'] ?? '')->toContain('Kiko');

    $kidsVoice = Voice::query()->where('slug', 'kiko')->firstOrFail();

    $audioJob = $this->actingAs($owner)
        ->postJson("/api/projects/{$uuid}/voice/audio", [
            'script_text' => (string) $project->render_settings['voice_script'],
            'voice_id' => $kidsVoice->id,
            'style_note' => 'Bacakan dengan suara anak kecil yang ceria',
        ])
        ->assertAccepted();

    $audioRes = $this->actingAs($owner)
        ->getJson('/api/jobs/'.$audioJob->json('job.uuid'))
        ->assertOk()
        ->assertJsonPath('status', 'succeeded');

    $audioUrl = (string) $audioRes->json('result.audio_url');
    expect($audioUrl)->toContain('/api/assets/')
        ->and($owner->fresh()->credit_balance)->toBe(4);

    // Owner can fetch WAV audio cleanly via signed URL; other user gets 403
    $this->actingAs($owner)->get($audioUrl)->assertOk();
    $this->actingAs($otherUser)->get($audioUrl)->assertForbidden();
});

it('splits 5-minute narration scripts (~650 words) into multiple compact TTS chunks under timeout threshold', function () {
    $this->seed(DatabaseSeeder::class);

    $ttsChunkCount = 0;
    Http::fake([
        'https://generativelanguage.googleapis.com/v1beta/models?*' => Http::response(['models' => []], 200),
        'https://generativelanguage.googleapis.com/v1beta/models/*:generateContent*' => function ($request) use (&$ttsChunkCount) {
            $body = $request->data();
            $modalities = $body['generationConfig']['responseModalities'] ?? [];
            if (in_array('AUDIO', $modalities, true)) {
                $ttsChunkCount++;
                $sentText = (string) ($body['contents'][0]['parts'][0]['text'] ?? '');
                expect($sentText)->not->toContain('Bacakan dengan gaya')
                    ->and($sentText)->not->toContain('(Bahasa:');
                $pcm = str_repeat("\x00\x01", 24000);

                return Http::response([
                    'candidates' => [[
                        'content' => ['parts' => [['inlineData' => [
                            'mimeType' => 'audio/L16',
                            'data' => base64_encode($pcm),
                        ]]]],
                    ]],
                ], 200);
            }

            return Http::response([], 404);
        },
    ]);

    $owner = User::factory()->create(['credit_balance' => 4]);
    app(ApiKeyService::class)->store($owner, ApiKeyProvider::Gemini, ['api_key' => 'AIzaVoiceChunkKey000001']);

    $createRes = $this->actingAs($owner)
        ->postJson('/api/projects', [
            'type' => 'voice',
            'topic' => 'Uji pemecahan naskah panjang',
            'language_code' => 'id',
            'duration_minutes' => 5,
        ])
        ->assertCreated();

    $uuid = $createRes->json('project.uuid');
    $voice = Voice::query()->firstOrFail();

    // ~650 words / ~4400 chars matching a 5-minute Indonesian narration
    $longScript = str_repeat('Seorang pelajar berjalan menuju ruang ujian dengan tekad kuat dan doa tulus di hatinya. ', 46);

    $audioJob = $this->actingAs($owner)
        ->postJson("/api/projects/{$uuid}/voice/audio", [
            'script_text' => $longScript,
            'voice_id' => $voice->id,
        ])
        ->assertAccepted();

    $this->actingAs($owner)
        ->getJson('/api/jobs/'.$audioJob->json('job.uuid'))
        ->assertOk()
        ->assertJsonPath('status', 'succeeded');

    expect($ttsChunkCount)->toBeGreaterThanOrEqual(5);
});

it('strips trailing C2PA/JUMBF metadata chunks from WAV TTS responses so chunk seams stay clean', function () {
    $this->seed(DatabaseSeeder::class);

    $pcmBody = str_repeat(pack('s', 1200).pack('s', -1200), 6000); // 12,000 samples = 24,000 bytes PCM
    $c2paTrailer = 'C2PA'.pack('V', 32).str_repeat('X', 32);
    $riffHeader = 'RIFF'
        .pack('V', 36 + strlen($pcmBody) + strlen($c2paTrailer))
        .'WAVEfmt '
        .pack('V', 16)
        .pack('v', 1)
        .pack('v', 1)
        .pack('V', 24000)
        .pack('V', 48000)
        .pack('v', 2)
        .pack('v', 16)
        .'data'
        .pack('V', strlen($pcmBody));
    $fakeWavWithC2pa = $riffHeader.$pcmBody.$c2paTrailer;

    Http::fake([
        'https://generativelanguage.googleapis.com/v1beta/models?*' => Http::response(['models' => []], 200),
        'https://generativelanguage.googleapis.com/v1beta/models/*:generateContent*' => Http::response([
            'candidates' => [[
                'content' => ['parts' => [['inlineData' => [
                    'mimeType' => 'audio/wav',
                    'data' => base64_encode($fakeWavWithC2pa),
                ]]]],
            ]],
        ], 200),
    ]);

    $owner = User::factory()->create(['credit_balance' => 4]);
    app(ApiKeyService::class)->store($owner, ApiKeyProvider::Gemini, ['api_key' => 'AIzaVoiceC2paStripKey01']);
    $key = $owner->apiKeys()->firstOrFail();
    $voice = Voice::query()->firstOrFail();

    // 2 chunks (~160 words)
    $script = str_repeat('Kalimat cerita anak yang bersih tanpa noise sambungan sama sekali. ', 18);
    $audio = app(App\Providers\Ai\GeminiProvider::class)->synthesize($script, $voice, null, 'id', $key);

    expect($audio->bytes)->not->toContain('C2PA')
        ->and($audio->bytes)->not->toContain('XXXXXXXX');
});

it('detects unvocalized Arabic, injects Tashkeel instructions, and adds Harakat via API', function () {
    $this->seed(DatabaseSeeder::class);

    $service = \App\Services\Studio\ArabicTashkeelService::class;
    expect($service::needsTashkeel('بسم الله الرحمن الرحيم الحمد لله رب العالمين'))->toBeTrue()
        ->and($service::needsTashkeel('بِسْمِ اللَّهِ الرَّحْمَٰنِ الرَّحِيمِ'))->toBeFalse()
        ->and($service::promptInstruction('ar', 'Kisah nabi'))->toContain('تشكيل');

    Http::fake([
        'https://generativelanguage.googleapis.com/v1beta/models?*' => Http::response(['models' => []], 200),
        'https://generativelanguage.googleapis.com/v1beta/models/*:generateContent*' => Http::response([
            'candidates' => [[
                'content' => ['parts' => [['text' => json_encode([
                    'vocalized_text' => 'بِسْمِ اللَّهِ الرَّحْمَٰنِ الرَّحِيمِ',
                ])]]],
            ]],
        ], 200),
    ]);

    $owner = User::factory()->create(['credit_balance' => 4]);
    app(ApiKeyService::class)->store($owner, ApiKeyProvider::Gemini, ['api_key' => 'AIzaVoiceArabicKey0001']);

    $this->actingAs($owner)
        ->postJson('/api/tools/arabic-harakat', ['text' => 'بسم الله الرحمن الرحيم'])
        ->assertOk()
        ->assertJsonPath('vocalized_text', 'بِسْمِ اللَّهِ الرَّحْمَٰنِ الرَّحِيمِ');

    // Automatically splits inline mixed Indonesian + Arabic onto separate lines (idempotent)
    $mixed = 'Mari kita resapi firman-Nya: وَاصْبِرْ وَمَا صَبْرُكَ إِلَّا بِاللَّهِ. Dan bersabarlah! Stay strong.';
    $expected = "Mari kita resapi firman-Nya:\nوَاصْبِرْ وَمَا صَبْرُكَ إِلَّا بِاللَّهِ.\nDan bersabarlah! Stay strong.";

    expect($service::formatMultilingualLines($mixed))->toBe($expected)
        ->and($service::formatMultilingualLines($expected))->toBe($expected)
        ->and($service::formatMultilingualLines("بِسْمِ اللَّهِ الرَّحْمَٰنِ الرَّحِيمِ.\nوَالْعَصْرِ."))
        ->toBe("بِسْمِ اللَّهِ الرَّحْمَٰنِ الرَّحِيمِ.\nوَالْعَصْرِ.");
});

it('automatically formats mixed Indonesian, English, and Arabic lines when generating voice scripts', function () {
    $this->seed(DatabaseSeeder::class);

    Http::fake([
        'https://generativelanguage.googleapis.com/v1beta/models?*' => Http::response(['models' => []], 200),
        'https://generativelanguage.googleapis.com/v1beta/models/*:generateContent*' => Http::response([
            'candidates' => [[
                'content' => ['parts' => [['text' => json_encode([
                    'title' => 'Sabar Tiga Bahasa',
                    'narration' => 'Selamat pagi sahabat, stay strong! Ingatlah firman-Nya: وَاصْبِرْ وَمَا صَبْرُكَ إِلَّا بِاللَّهِ. Semoga harimu berkah.',
                ])]]],
            ]],
        ], 200),
    ]);

    $owner = User::factory()->create(['credit_balance' => 4]);
    app(ApiKeyService::class)->store($owner, ApiKeyProvider::Gemini, ['api_key' => 'AIzaVoiceMultiKey0001']);

    $createRes = $this->actingAs($owner)
        ->postJson('/api/projects', [
            'type' => 'voice',
            'topic' => 'Motivasi pagi islami campur Inggris dan ayat Arab',
            'language_code' => 'id',
            'duration_minutes' => 1,
        ])
        ->assertCreated();

    $uuid = $createRes->json('project.uuid');
    $project = Project::query()->where('uuid', $uuid)->firstOrFail();

    $this->actingAs($owner)
        ->postJson("/api/projects/{$uuid}/voice/script", [
            'idea' => 'Motivasi pagi islami campur Inggris dan ayat Arab',
            'duration_minutes' => 1,
            'language_code' => 'id',
            'tone' => 'Campuran ID + EN + doa Arab',
        ])
        ->assertAccepted();

    $project->refresh();
    expect($project->render_settings['voice_script'] ?? '')
        ->toBe("Selamat pagi sahabat, stay strong! Ingatlah firman-Nya:\nوَاصْبِرْ وَمَا صَبْرُكَ إِلَّا بِاللَّهِ.\nSemoga harimu berkah.");
});

it('exposes Javanese language and adult plus kid VO voices and injects Basa Jawa rules in script prompts', function () {
    $this->seed(DatabaseSeeder::class);

    $owner = User::factory()->create(['credit_balance' => 4]);

    $catalog = $this->actingAs($owner)->getJson('/api/catalog')->assertOk();
    expect(collect($catalog->json('languages'))->pluck('code'))->toContain('jv');

    $jvVoices = collect($catalog->json('voices'))
        ->where('category', 'Bahasa Jawa (Dewasa & Anak)');
    expect($jvVoices)->toHaveCount(6)
        ->and($jvVoices->where('gender', 'male'))->toHaveCount(3)
        ->and($jvVoices->where('gender', 'female'))->toHaveCount(3);

    $capturedSystem = '';
    Http::fake([
        'https://generativelanguage.googleapis.com/v1beta/models?*' => Http::response(['models' => []], 200),
        'https://generativelanguage.googleapis.com/v1beta/models/*:generateContent*' => function ($request) use (&$capturedSystem) {
            $capturedSystem = (string) ($request->data()['systemInstruction']['parts'][0]['text'] ?? '');

            return Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => json_encode([
                        'title' => 'Piwulang Esuk',
                        'narration' => 'Sugeng enjang para sedherek. Ayo padha njaga budi pekerti lan tansah rukun marang sapadha-padha.',
                    ])]]],
                ]],
            ], 200);
        },
    ]);

    app(ApiKeyService::class)->store($owner, ApiKeyProvider::Gemini, ['api_key' => 'AIzaVoiceJawaKey0001']);

    $createRes = $this->actingAs($owner)
        ->postJson('/api/projects', [
            'type' => 'voice',
            'topic' => 'Dongeng kancil lan baya nganggo basa Jawa',
            'language_code' => 'jv',
            'duration_minutes' => 1,
        ])
        ->assertCreated();

    $uuid = (string) $createRes->json('project.uuid');

    $this->actingAs($owner)
        ->postJson("/api/projects/{$uuid}/voice/script", [
            'idea' => 'Dongeng kancil lan baya nganggo basa Jawa',
            'duration_minutes' => 1,
            'language_code' => 'jv',
        ])
        ->assertAccepted();

    $project = Project::query()->where('uuid', $uuid)->firstOrFail();
    expect($capturedSystem)->toContain('Bahasa Jawa')
        ->and($project->render_settings['voice_script'] ?? '')
        ->toContain('Sugeng enjang');
});
