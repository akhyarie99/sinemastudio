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
