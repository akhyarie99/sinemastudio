<?php

declare(strict_types=1);

use App\Enums\ApiKeyProvider;
use App\Models\Project;
use App\Models\User;
use App\Services\Keys\ApiKeyService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Http;

it('runs full Motion MVP flow: create project -> script -> voice -> scene plan -> manual edit', function () {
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

            $userText = (string) ($body['contents'][0]['parts'][0]['text'] ?? '');
            if (str_contains($userText, 'Naskah narasi:')) {
                return Http::response([
                    'candidates' => [[
                        'content' => ['parts' => [['text' => json_encode([
                            'version' => 1,
                            'style' => 'stickman',
                            'orientation' => '9:16',
                            'fps' => 30,
                            'extra_field' => 'must_be_removed',
                            'scenes' => [[
                                'id' => 's1',
                                'duration_ms' => 1500, // clamped to 3000 then aligned to audio
                                'title_big' => 'JUDUL TERLALU PANJANG SEKALI LEBIH ENAM KATA',
                                'narration' => 'Halo semuanya ini cerita singkat.',
                                'background' => ['preset' => 'ruang_tamu', 'variant' => 1],
                                'actors' => [[
                                    'id' => 'a1',
                                    'type' => 'stickman',
                                    'pos' => [0.5, 0.8],
                                    'scale' => 1.0,
                                    'expression' => 'senang',
                                    'action' => 'melambai',
                                ]],
                            ]],
                        ])]]],
                    ]],
                ], 200);
            }

            return Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => json_encode([
                        'title' => 'Rahasia Fokus',
                        'narration' => 'Halo semuanya ini cerita singkat tentang fokus bekerja.',
                    ])]]],
                ]],
            ], 200);
        },
    ]);

    $user = User::factory()->create(['credit_balance' => 4]);
    app(ApiKeyService::class)->store($user, ApiKeyProvider::Gemini, ['api_key' => 'AIzaMotionTestKey00000001']);

    $createRes = $this->actingAs($user)
        ->postJson('/api/projects', [
            'type' => 'motion',
            'motion_style_slug' => 'stickman',
        ])
        ->assertCreated();

    $uuid = (string) $createRes->json('project.uuid');
    $this->actingAs($user)->get("/motion/{$uuid}")->assertOk();

    // Generate script
    $scriptJob = $this->actingAs($user)
        ->postJson("/api/projects/{$uuid}/motion/script", [
            'idea' => 'Cara menjaga fokus belajar',
            'duration_minutes' => 1,
        ])
        ->assertStatus(202)
        ->json('job.uuid');

    $this->actingAs($user)->getJson("/api/jobs/{$scriptJob}")
        ->assertOk()
        ->assertJsonPath('status', 'succeeded');

    // Generate voice
    $project = Project::query()->where('uuid', $uuid)->firstOrFail();
    $voiceJob = $this->actingAs($user)
        ->postJson("/api/projects/{$uuid}/motion/voice", [
            'script_text' => 'Halo semuanya ini cerita singkat.',
            'voice_id' => $project->voice_id,
        ])
        ->assertStatus(202)
        ->json('job.uuid');

    $this->actingAs($user)->getJson("/api/jobs/{$voiceJob}")
        ->assertOk()
        ->assertJsonPath('status', 'succeeded');

    // Generate scene plan (with sanitization + auto-fix log)
    $planJob = $this->actingAs($user)
        ->postJson("/api/projects/{$uuid}/motion/plan", [
            'script_text' => 'Halo semuanya ini cerita singkat.',
            'orientation' => '9:16',
            'show_subtitle' => true,
        ])
        ->assertStatus(202)
        ->json('job.uuid');

    $planRes = $this->actingAs($user)->getJson("/api/jobs/{$planJob}")->assertOk();
    expect($planRes->json('status'))->toBe('succeeded')
        ->and($planRes->json('result.auto_fix_log'))->not->toBeEmpty();

    // Manual JSON save strips unknown fields
    $manual = $planRes->json('result.plan');
    $manual['foreign_key'] = 'strip-me';
    $this->actingAs($user)
        ->putJson("/api/projects/{$uuid}/motion/plan", ['plan' => $manual])
        ->assertOk()
        ->assertJsonMissingPath('motion_plan.plan.foreign_key');
});

it('auto-populates missing stickman actors cleanly in MotionPlanSanitizer', function () {
    $sanitizer = app(\App\Services\Motion\MotionPlanSanitizer::class);
    $res = $sanitizer->sanitize(
        raw: [
            'version' => 1,
            'style' => 'stickman_prehistoric',
            'orientation' => '9:16',
            'fps' => 30,
            'scenes' => [[
                'id' => 's1',
                'duration_ms' => 5000,
                'narration' => 'Aku berjalan menelusuri jejak di hutan purba.',
                'background' => ['preset' => 'gua_purba', 'variant' => 1],
                'actors' => [],
            ]],
        ],
        styleRenderer: 'stickman_prehistoric',
    );

    expect($res['plan']['scenes'][0]['actors'])->toHaveCount(1)
        ->and($res['plan']['scenes'][0]['actors'][0]['action'])->toBe('berjalan')
        ->and($res['plan']['scenes'][0]['actors'][0]['variant'])->toBe('purba');
});

it('grounds floating corner actors/objects and diversifies identical camera/blocking in MotionPlanSanitizer', function () {
    $sanitizer = app(\App\Services\Motion\MotionPlanSanitizer::class);
    $res = $sanitizer->sanitize(
        raw: [
            'version' => 1,
            'style' => 'roblox_blocky',
            'orientation' => '9:16',
            'fps' => 30,
            'scenes' => [
                [
                    'id' => 's1',
                    'duration_ms' => 4500,
                    'narration' => 'Misteri hilangnya anak kecil di pinggir sungai.',
                    'background' => ['preset' => 'hutan', 'variant' => 1],
                    'actors' => [[
                        'id' => 'a1',
                        'type' => 'roblox_blocky',
                        'variant' => 'anak',
                        'pos' => [0.08, 0.2],
                        'scale' => 1.0,
                        'expression' => 'kaget',
                        'action' => 'berdiri',
                    ]],
                    'objects' => [['type' => 'pohon', 'pos' => [0.95, 0.1]]],
                    'camera' => ['move' => 'zoom_in_pelan'],
                    'transition_in' => 'fade',
                ],
                [
                    'id' => 's2',
                    'duration_ms' => 4500,
                    'narration' => 'Semua tetangga panik mencari jejaknya semalaman.',
                    'background' => ['preset' => 'langit_malam', 'variant' => 2],
                    'actors' => [[
                        'id' => 'a1',
                        'type' => 'roblox_blocky',
                        'variant' => 'anak',
                        'pos' => [0.08, 0.2],
                        'scale' => 1.0,
                        'expression' => 'bingung',
                        'action' => 'berjalan',
                    ]],
                    'objects' => [],
                    'camera' => ['move' => 'zoom_in_pelan'],
                    'transition_in' => 'fade',
                ],
            ],
        ],
        styleRenderer: 'roblox_blocky',
    );

    $s1 = $res['plan']['scenes'][0];
    $s2 = $res['plan']['scenes'][1];

    expect($s1['actors'][0]['pos'][0])->toBeGreaterThanOrEqual(0.2)
        ->and($s1['actors'][0]['pos'][1])->toBeGreaterThanOrEqual(0.72)
        ->and($s1['objects'][0]['pos'][1])->toBeGreaterThanOrEqual(0.72)
        ->and($s1['actors'][0]['pos'][0])->not->toBe($s2['actors'][0]['pos'][0])
        ->and($s1['camera']['move'])->not->toBe($s2['camera']['move'])
        ->and($res['plan']['palette']['accent'])->toBe('#DC2626');
});
