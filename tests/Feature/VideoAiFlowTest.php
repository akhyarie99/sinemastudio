<?php

declare(strict_types=1);

use App\Enums\ApiKeyProvider;
use App\Enums\ApiKeyStatus;
use App\Models\Project;
use App\Models\User;
use App\Services\Keys\ApiKeyService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Http;

function validPngBytes(): string
{
    $img = imagecreatetruecolor(64, 64);
    ob_start();
    imagepng($img);
    imagedestroy($img);

    return (string) ob_get_clean();
}

it('executes Video AI core flow: angles -> 10m script (16 scenes x 4 shots) -> DNA lock -> batch with 429 key rotation & SSE', function () {
    $this->seed(DatabaseSeeder::class);

    $cfCalls = 0;

    Http::fake([
        'https://generativelanguage.googleapis.com/v1beta/models?*' => Http::response(['models' => []], 200),
        'https://generativelanguage.googleapis.com/v1beta/models/*:generateContent*' => function ($request) {
            $body = $request->data();
            $modalities = $body['generationConfig']['responseModalities'] ?? [];
            if (in_array('AUDIO', $modalities, true)) {
                $pcm = str_repeat("\x00\x01", 24000);

                return Http::response([
                    'candidates' => [[
                        'content' => ['parts' => [['inlineData' => ['mimeType' => 'audio/L16', 'data' => base64_encode($pcm)]]]],
                    ]],
                ], 200);
            }

            $userText = (string) ($body['contents'][0]['parts'][0]['text'] ?? '');

            if (str_starts_with($userText, 'Topik:')) {
                return Http::response([
                    'candidates' => [[
                        'content' => ['parts' => [['text' => json_encode([
                            'angles' => [
                                ['title' => 'Armada Laut Majapahit', 'perspective' => 'Sudut pandang maritim.', 'hook' => 'Pernah dengar armada terbesar Nusantara?'],
                                ['title' => 'Rahasia Gajah Mada', 'perspective' => 'Diplomasi dan strategi.', 'hook' => 'Satu sumpah mengubah peta Asia Tenggara.'],
                                ['title' => 'Jatuhnya Kemaharajaan', 'perspective' => 'Pelajaran sejarah.', 'hook' => 'Mengapa kerajaan besar itu runtuh?'],
                            ],
                        ])]]],
                    ]],
                ], 200);
            }

            if (str_contains($userText, 'Batch: tulis tepat')) {
                preg_match('/\((\d+)–(\d+)\)/', $userText, $m);
                $from = (int) ($m[1] ?? 1);
                $to = (int) ($m[2] ?? 6);
                $scenes = [];
                for ($i = $from; $i <= $to; $i++) {
                    $scenes[] = [
                        'index' => $i,
                        'title' => "Babak Sejarah {$i}",
                        'narration' => "Narasi dokumenter untuk babak {$i}.",
                        'shots' => [
                            ['title' => 'Establishing', 'visual_prompt' => "Kapal layar besar abad 14 babak {$i}"],
                            ['title' => 'Detail', 'visual_prompt' => "Peta kayu kuno babak {$i}"],
                            ['title' => 'Aksi', 'visual_prompt' => "Pelaut mengarahkan kemudi babak {$i}"],
                            ['title' => 'Penutup', 'visual_prompt' => "Matahari terbenam di lautan babak {$i}"],
                        ],
                    ];
                }

                return Http::response([
                    'candidates' => [[
                        'content' => ['parts' => [['text' => json_encode(['scenes' => $scenes])]]],
                    ]],
                ], 200);
            }

            if (str_contains($userText, 'Judul utama:')) {
                return Http::response([
                    'candidates' => [[
                        'content' => ['parts' => [['text' => json_encode([
                            'titles' => ['Armada Laut Majapahit', 'Sejarah Maritim Nusantara', 'Rahasia Kejayaan Majapahit'],
                            'description' => 'Dokumenter sejarah maritim Nusantara. Jangan lupa like dan subscribe.',
                            'hashtags' => ['#sejarah', '#majapahit', '#nusantara', '#dokumenter', '#maritim', '#edukasi'],
                            'thumbnail_prompt' => 'cinematic 14th century Javanese fleet at sunset, bold composition, no text',
                        ])]]],
                    ]],
                ], 200);
            }

            return Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => json_encode([
                        'prompt_en' => '14th century wooden warship sailing on calm ocean, golden hour, no text, no watermark, no logo',
                    ])]]],
                ]],
            ], 200);
        },
        'https://api.cloudflare.com/*' => function ($request) use (&$cfCalls) {
            $cfCalls++;
            // Key verification passes (first 2 calls), then first image generation hits 429, next succeeds.
            if ($cfCalls === 3) {
                return Http::response(['errors' => [['message' => 'rate limited']]], 429);
            }

            return Http::response([
                'result' => ['image' => base64_encode(validPngBytes())],
            ], 200);
        },
    ]);

    $user = User::factory()->create();
    /** @var ApiKeyService $keyService */
    $keyService = app(ApiKeyService::class);
    $keyService->store($user, ApiKeyProvider::Gemini, ['api_key' => 'AIzaVideoAiGeminiKey0001']);
    $cf1 = $keyService->store($user, ApiKeyProvider::Cloudflare, ['account_id' => 'acct-1', 'api_token' => 'tok-1-aaaaaaaa']);
    $keyService->store($user, ApiKeyProvider::Cloudflare, ['account_id' => 'acct-2', 'api_token' => 'tok-2-bbbbbbbb']);

    $projRes = $this->actingAs($user)
        ->postJson('/api/projects', [
            'type' => 'video',
            'niche_slug' => 'sejarah-peradaban',
            'topic' => 'Kejayaan Armada Laut Majapahit',
            'language_code' => 'id',
        ])
        ->assertCreated();

    $uuid = (string) $projRes->json('project.uuid');

    // Angles
    $angleJob = $this->actingAs($user)
        ->postJson("/api/projects/{$uuid}/angles", [
            'topic' => 'Kejayaan Armada Laut Majapahit',
            'language_code' => 'id',
        ])
        ->assertStatus(202)
        ->json('job.uuid');

    $this->actingAs($user)->getJson("/api/jobs/{$angleJob}")
        ->assertOk()
        ->assertJsonPath('status', 'succeeded')
        ->assertJsonCount(3, 'result.angles');

    // Script 10 min -> 16 scenes x 4 shots = 64 shots
    $scriptJob = $this->actingAs($user)
        ->postJson("/api/projects/{$uuid}/script", [
            'angle_index' => 0,
            'duration_minutes' => 10,
        ])
        ->assertStatus(202)
        ->json('job.uuid');

    $this->actingAs($user)->getJson("/api/jobs/{$scriptJob}")
        ->assertOk()
        ->assertJsonPath('status', 'succeeded')
        ->assertJsonPath('result.scene_count', 16);

    $project = Project::query()->where('uuid', $uuid)->with('scenes.shots')->firstOrFail();
    expect($project->scenes)->toHaveCount(16)
        ->and($project->scenes->first()->shots)->toHaveCount(4);

    // Apply Character DNA twice -> must not stack
    $dnaPayload = [
        'name' => 'Laksamana Nala',
        'age_gender' => 'Pria 40 tahun',
        'clothing' => 'baju zirah Nusantara',
    ];
    $this->actingAs($user)->postJson("/api/projects/{$uuid}/character-dna", $dnaPayload)->assertOk();
    $this->actingAs($user)->postJson("/api/projects/{$uuid}/character-dna", $dnaPayload)->assertOk();

    $firstPrompt = $project->scenes->first()->shots->first()->fresh()->image_prompt;
    expect(substr_count($firstPrompt, '[CHARACTER LOCK:'))->toBe(1);

    // Batch generate (1 VO + 1 Shot Image) -> CF #1 hits 429, rotates to CF #2 and completes!
    $scene = $project->scenes->first();
    $shot = $scene->shots->first();

    $batchRes = $this->actingAs($user)
        ->postJson("/api/projects/{$uuid}/batches", [
            'scene_voice_ids' => [$scene->id],
            'shot_image_ids' => [$shot->id],
            'gap_seconds' => 5,
            'aspect' => '16:9',
        ])
        ->assertStatus(202);

    $batchUuid = (string) $batchRes->json('batch.uuid');

    expect($cf1->fresh()->status)->toBe(ApiKeyStatus::Cooldown)
        ->and($scene->fresh()->voice_status)->toBe('ready')
        ->and($shot->fresh()->image_status)->toBe('ready');

    // SSE stream returns progress event
    $streamRes = $this->actingAs($user)->get("/api/batches/{$batchUuid}/stream?once=1");
    $streamRes->assertOk();
    expect($streamRes->streamedContent())->toContain('"done":2');

    // Storyboard page renders
    $this->actingAs($user)->get("/projects/{$uuid}/storyboard")->assertOk();

    // Random camera effects vary across shots without uniform repetition
    $camRes = $this->actingAs($user)
        ->postJson("/api/projects/{$uuid}/apply-camera-all", ['camera_effect' => 'random'])
        ->assertOk();
    $shotEffects = (array) $camRes->json('shot_effects');
    expect(count($shotEffects))->toBe(64)
        ->and(count(array_unique(array_values($shotEffects))))->toBeGreaterThan(1);

    // Downloading voice asset directly includes scene & project narration title in Content-Disposition
    $voiceAsset = $scene->fresh()->voiceAsset;
    expect($voiceAsset)->not->toBeNull();
    $signedVoiceUrl = URL::temporarySignedRoute('api.assets.download', now()->addMinutes(5), ['asset' => $voiceAsset->uuid]);
    $dlRes = $this->actingAs($user)->get($signedVoiceUrl)->assertOk();
    $disp = (string) $dlRes->headers->get('Content-Disposition');
    expect($disp)->toContain('Adegan_1_')
        ->and($disp)->toContain('.wav')
        ->and($disp)->not->toContain('download.wav');

    // Dual visual style fusion clears cached prompt_en and injects hybrid suffix
    $secondaryStyle = \App\Models\VisualStyle::query()->where('id', '!=', $project->visual_style_id)->firstOrFail();
    $this->actingAs($user)
        ->patchJson("/api/projects/{$uuid}", [
            'render_settings' => ['secondary_visual_style_id' => $secondaryStyle->id],
        ])
        ->assertOk();
    expect($shot->fresh()->image_prompt_en)->toBeNull();
});
