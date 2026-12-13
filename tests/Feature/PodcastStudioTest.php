<?php

declare(strict_types=1);

use App\Enums\ApiKeyProvider;
use App\Models\Project;
use App\Models\User;
use App\Models\Voice;
use App\Services\Keys\ApiKeyService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;

function fakePngBytes(): string
{
    $im = imagecreatetruecolor(64, 64);
    ob_start();
    imagepng($im);
    $bytes = (string) ob_get_clean();
    imagedestroy($im);

    return $bytes;
}

it('runs full 2-character Podcast Studio flow (script, state, dual-voice WAV audio with timings) and blocks cross-user access', function () {
    $this->seed(DatabaseSeeder::class);

    $ttsVoicesCalled = [];
    $pngBytes = fakePngBytes();

    Http::fake([
        'https://generativelanguage.googleapis.com/v1beta/models?*' => Http::response(['models' => []], 200),
        'https://api.cloudflare.com/client/v4/user/tokens/verify' => Http::response(['success' => true], 200),
        'https://api.cloudflare.com/client/v4/accounts/*/ai/run/*' => Http::response($pngBytes, 200, ['Content-Type' => 'image/png']),
        'https://generativelanguage.googleapis.com/v1beta/models/*:generateContent*' => function ($request) use (&$ttsVoicesCalled) {
            $body = $request->data();
            $modalities = $body['generationConfig']['responseModalities'] ?? [];
            if (in_array('AUDIO', $modalities, true)) {
                $voiceName = $body['generationConfig']['speechConfig']['voiceConfig']['prebuiltVoiceConfig']['voiceName'] ?? '';
                $ttsVoicesCalled[] = $voiceName;

                // 0.8s mono 24kHz PCM with non-silent amplitude
                $pcm = str_repeat("\x00\x05", 19200);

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
                        'title' => 'Podcast Sabar & Konsisten',
                        'host_dna' => '30yo Indonesian male host wearing dark polo shirt and headphones',
                        'guest_dna' => '28yo Indonesian female guest wearing sage hijab and blazer',
                        'studio_dna' => 'warm wood podcast table with two studio microphones',
                        'turns' => [
                            [
                                'speaker' => 'host',
                                'emotion' => 'antusias',
                                'camera_angle' => 'wide_two_shot',
                                'image_prompt' => 'Wide two-shot of host and guest in warm podcast studio',
                                'flow_prompt' => 'Subtle dolly in while host speaks enthusiastically',
                                'text' => 'Selamat pagi pendengar setia! Hari ini kita bahas consistency in faith.',
                            ],
                            [
                                'speaker' => 'guest',
                                'emotion' => 'tenang',
                                'camera_angle' => 'mcu_guest',
                                'image_prompt' => 'Medium close-up of guest smiling warmly in podcast studio',
                                'flow_prompt' => 'Soft push-in as guest calmly explains with gentle hand gesture',
                                'text' => 'Betul sekali Mas Dimas. Mari resapi firman Allah: وَاصْبِرْ وَمَا صَبْرُكَ إِلَّا بِاللَّهِ. Luar biasa tenang maknanya.',
                            ],
                        ],
                    ])]]],
                ]],
            ], 200);
        },
    ]);

    $owner = User::factory()->create(['credit_balance' => 4]);
    $otherUser = User::factory()->create(['credit_balance' => 4]);
    app(ApiKeyService::class)->store($owner, ApiKeyProvider::Gemini, ['api_key' => 'AIzaPodcastStudioKey001']);
    app(ApiKeyService::class)->store($owner, ApiKeyProvider::Cloudflare, ['account_id' => 'cf-acc-12345', 'api_token' => 'cf-tok-1234567890']);

    $createRes = $this->actingAs($owner)
        ->postJson('/api/projects', [
            'type' => 'podcast',
            'topic' => 'Konsisten dan sabar di era AI',
            'language_code' => 'id',
            'duration_minutes' => 2,
            'aspect_ratio' => '9:16',
            'podcast_style' => 'kajian_islami',
        ])
        ->assertCreated();

    $uuid = $createRes->json('project.uuid');
    $project = Project::query()->where('uuid', $uuid)->firstOrFail();

    expect($project->type->value)->toBe('podcast')
        ->and($project->render_settings['podcast_state']['podcast_style'] ?? '')->toBe('kajian_islami');

    $this->actingAs($owner)->get("/podcast/{$uuid}")->assertOk();
    $this->actingAs($otherUser)->get("/podcast/{$uuid}")->assertForbidden();

    // 1. Generate Dialogue Script
    $this->actingAs($owner)
        ->postJson("/api/projects/{$uuid}/podcast/script", [
            'idea' => 'Konsisten dan sabar dengan doa Arab',
            'duration_minutes' => 2,
            'language_code' => 'id',
            'podcast_style' => 'kajian_islami',
            'host_name' => 'Dimas',
            'guest_name' => 'Ustadzah Salma',
        ])
        ->assertAccepted();

    $project->refresh();
    $turns = $project->render_settings['podcast_state']['turns'] ?? [];
    expect(count($turns))->toBe(2)
        ->and($turns[0]['speaker'])->toBe('host')
        ->and($turns[1]['speaker'])->toBe('guest')
        ->and($turns[1]['text'])->toContain("\nوَاصْبِرْ وَمَا صَبْرُكَ إِلَّا بِاللَّهِ.\n");

    // 2. Save visual studio state (2 characters, backdrop, subtitle style)
    $hostVoice = Voice::query()->where('slug', 'dimas')->firstOrFail();
    $guestVoice = Voice::query()->where('slug', 'nadia')->firstOrFail();

    $this->actingAs($owner)
        ->putJson("/api/projects/{$uuid}/podcast/state", [
            'title' => 'Episode 1: Sabar & Konsisten',
            'aspect_ratio' => '16:9',
            'state' => [
                'host_name' => 'Dimas',
                'guest_name' => 'Nadia',
                'host_voice_id' => $hostVoice->id,
                'guest_voice_id' => $guestVoice->id,
                'host_avatar' => 'pria_peci',
                'guest_avatar' => 'wanita_hijab',
                'backdrop_theme' => 'islamic_majlis',
                'show_subtitle' => true,
                'subtitle_box' => false,
                'turns' => $turns,
            ],
        ])
        ->assertOk()
        ->assertJsonPath('title', 'Episode 1: Sabar & Konsisten');

    // 3. Synthesize Dual-Voice Dialogue WAV Audio & Verify Per-Turn Timings
    $audioJobRes = $this->actingAs($owner)
        ->postJson("/api/projects/{$uuid}/podcast/audio", [
            'turns' => $turns,
            'host_voice_id' => $hostVoice->id,
            'guest_voice_id' => $guestVoice->id,
            'host_name' => 'Dimas',
            'guest_name' => 'Nadia',
        ])
        ->assertAccepted();

    expect($ttsVoicesCalled)->toBe([$hostVoice->provider_voice, $guestVoice->provider_voice]);

    $project->refresh();
    $timedTurns = $project->render_settings['podcast_state']['turns'] ?? [];
    expect($project->render_settings['podcast_audio_duration_ms'] ?? 0)->toBeGreaterThan(1500)
        ->and($timedTurns[0]['start_ms'])->toBe(0)
        ->and($timedTurns[0]['end_ms'])->toBeGreaterThan(700)
        ->and($timedTurns[1]['start_ms'])->toBeGreaterThan($timedTurns[0]['end_ms'])
        ->and($timedTurns[1]['end_ms'])->toBeGreaterThan($timedTurns[1]['start_ms']);

    $jobStatus = $this->actingAs($owner)
        ->getJson('/api/jobs/'.$audioJobRes->json('job.uuid'))
        ->assertOk()
        ->assertJsonPath('status', 'succeeded');

    $audioUrl = (string) $jobStatus->json('result.audio_url');
    expect($audioUrl)->toContain('/api/assets/');

    $this->actingAs($owner)->get($audioUrl)->assertOk();
    $this->actingAs($otherUser)->get($audioUrl)->assertForbidden();

    // 4. Dual Character Lock: Generate Master Ref, Turn Keyframe PNG, Upload Flow MP4 & Verify Flow JSON Packet
    $this->actingAs($owner)
        ->postJson("/api/projects/{$uuid}/podcast/master-ref", [
            'role' => 'host',
            'mode' => 'generate',
        ])
        ->assertCreated()
        ->assertJsonStructure(['asset_uuid', 'url']);

    $this->actingAs($owner)
        ->postJson("/api/projects/{$uuid}/podcast/turns/0/image")
        ->assertCreated()
        ->assertJsonStructure(['asset_uuid', 'image_url', 'image_prompt']);

    $fakeMp4 = UploadedFile::fake()->create('shot_01_host.mp4', 120, 'video/mp4');
    $this->actingAs($owner)
        ->post("/api/projects/{$uuid}/podcast/turns/0/media", ['file' => $fakeMp4])
        ->assertCreated()
        ->assertJsonPath('is_video', true);

    $this->actingAs($owner)
        ->getJson("/api/projects/{$uuid}/podcast/flow-packet")
        ->assertOk()
        ->assertJsonPath('title', 'Episode 1: Sabar & Konsisten')
        ->assertJsonCount(2, 'shots')
        ->assertJsonPath('shots.0.filename', 'shot_01_host.mp4')
        ->assertJsonPath('shots.0.camera_angle', 'wide_two_shot');

    // 5. Download Chrome Extension ZIP bundle
    $zipRes = $this->actingAs($owner)
        ->get('/extensions/sinema-flow-companion.zip')
        ->assertOk();

    expect($zipRes->headers->get('content-type'))->toContain('application/zip');
});

it('exports Google Flow JSON packets and accepts uploaded Flow MP4 clips for Video AI and Motion projects', function () {
    $this->seed(DatabaseSeeder::class);

    $owner = User::factory()->create(['credit_balance' => 4]);

    // 1. Video AI project flow-packet
    $videoCreate = $this->actingAs($owner)
        ->postJson('/api/projects', [
            'type' => 'video',
            'niche_slug' => 'kisah-islami',
            'topic' => 'Keteladanan Imam Syafii',
            'language_code' => 'id',
            'duration_minutes' => 3,
            'aspect_ratio' => '16:9',
        ])
        ->assertCreated();

    $videoUuid = $videoCreate->json('project.uuid');
    $videoProject = Project::query()->where('uuid', $videoUuid)->firstOrFail();

    $scene = \App\Models\Scene::query()->create([
        'project_id' => $videoProject->id,
        'position' => 1,
        'title' => 'Adegan Pembuka',
        'narration' => 'Di sebuah negeri yang damai, ilmu menjadi cahaya kehidupan.',
        'emotion_note' => 'warm',
        'voice_status' => 'empty',
    ]);
    \App\Models\Shot::query()->create([
        'scene_id' => $scene->id,
        'position' => 1,
        'title' => 'Wide Establishing',
        'image_prompt' => 'Classical Islamic library with warm lantern light',
        'image_prompt_en' => 'Classical Islamic library with warm lantern light',
        'video_prompt' => 'Slow camera pan through dusty sunlit library shelves',
        'camera_effect' => 'zoom_in',
        'image_status' => 'empty',
        'video_status' => 'empty',
    ]);

    $this->actingAs($owner)
        ->getJson("/api/projects/{$videoUuid}/flow-packet")
        ->assertOk()
        ->assertJsonPath('project_type', 'video')
        ->assertJsonCount(1, 'shots')
        ->assertJsonPath('shots.0.filename', 'shot_01.mp4')
        ->assertJsonPath('shots.0.camera_angle', 'zoom_in');

    // 2. Motion project flow-packet & uploaded Flow MP4 clip
    $motionCreate = $this->actingAs($owner)
        ->postJson('/api/projects', [
            'type' => 'motion',
            'motion_style_slug' => 'stickman',
            'topic' => 'Kenapa fokus penting',
            'language_code' => 'id',
            'duration_minutes' => 1,
            'aspect_ratio' => '9:16',
        ])
        ->assertCreated();

    $motionUuid = $motionCreate->json('project.uuid');
    $motionProject = Project::query()->where('uuid', $motionUuid)->firstOrFail();

    \App\Models\MotionPlan::query()->create([
        'project_id' => $motionProject->id,
        'plan' => [
            'version' => 1,
            'style' => 'stickman',
            'orientation' => '9:16',
            'fps' => 30,
            'scenes' => [
                [
                    'id' => 'sc_1',
                    'start_ms' => 0,
                    'duration_ms' => 3500,
                    'title_big' => 'Fokus Utama',
                    'title_small' => 'Langkah 1',
                    'narration' => 'Satu hal kecil setiap hari lebih kuat dari seribu rencana.',
                    'subtitle' => 'Satu hal kecil setiap hari',
                    'background' => ['preset' => 'minimal_desk', 'variant' => 1],
                    'actors' => [['id' => 'a1', 'type' => 'stickman', 'variant' => 'casual', 'pos' => [0.5, 0.5], 'scale' => 1, 'expression' => 'determined', 'action' => 'pointing', 'props' => []]],
                    'objects' => [],
                    'camera' => ['move' => 'zoom_in'],
                    'transition_in' => 'cut',
                ],
            ],
        ],
    ]);

    $flowMp4 = UploadedFile::fake()->create('motion_01.mp4', 90, 'video/mp4');
    $this->actingAs($owner)
        ->post("/api/projects/{$motionUuid}/motion/scenes/0/video", ['file' => $flowMp4])
        ->assertCreated()
        ->assertJsonStructure(['asset_uuid', 'video_url']);

    $this->actingAs($owner)
        ->getJson("/api/projects/{$motionUuid}/motion/flow-packet")
        ->assertOk()
        ->assertJsonPath('project_type', 'motion')
        ->assertJsonCount(1, 'shots')
        ->assertJsonPath('shots.0.filename', 'motion_01.mp4')
        ->assertJsonPath('shots.0.camera_angle', 'zoom_in');
});
