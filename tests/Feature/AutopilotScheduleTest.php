<?php

declare(strict_types=1);

use App\Enums\ApiKeyProvider;
use App\Enums\ScheduleItemStatus;
use App\Models\ContentSchedule;
use App\Models\ContentScheduleItem;
use App\Models\Niche;
use App\Models\User;
use App\Models\VisualStyle;
use App\Models\Voice;
use App\Services\Keys\ApiKeyService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

function makeNonSilentPcm(int $samples = 24000): string
{
    $out = '';
    for ($i = 0; $i < $samples; $i++) {
        $val = (int) round(sin($i * 0.15) * 6000);
        $out .= pack('s', $val);
    }

    return $out;
}

function makeTinyPngBytes(): string
{
    // Minimal valid 16x16 PNG via GD
    $im = imagecreatetruecolor(16, 16);
    $bg = imagecolorallocate($im, 40, 110, 200);
    imagefilledrectangle($im, 0, 0, 15, 15, (int) $bg);
    ob_start();
    imagepng($im);
    $png = (string) ob_get_clean();
    imagedestroy($im);

    return $png;
}

function fakeAutopilotProviders(string $pcmBytes, string $pngBytes): void
{
    Http::fake([
        'https://generativelanguage.googleapis.com/v1beta/models?*' => Http::response(['models' => []], 200),
        'https://generativelanguage.googleapis.com/v1beta/models/*:generateContent*' => function ($request) use ($pcmBytes) {
            $body = $request->data();
            $modalities = $body['generationConfig']['responseModalities'] ?? [];
            if (in_array('AUDIO', $modalities, true)) {
                return Http::response([
                    'candidates' => [[
                        'content' => ['parts' => [['inlineData' => [
                            'mimeType' => 'audio/L16',
                            'data' => base64_encode($pcmBytes),
                        ]]]],
                    ]],
                ], 200);
            }

            $required = $body['generationConfig']['responseSchema']['required'] ?? [];
            if (in_array('prompt_en', $required, true)) {
                return Http::response([
                    'candidates' => [[
                        'content' => ['parts' => [['text' => json_encode([
                            'prompt_en' => 'Sunrise over misty valley, cinematic, no text, no watermark, no logo',
                        ])]]],
                    ]],
                ], 200);
            }

            if (in_array('angles', $required, true)) {
                return Http::response([
                    'candidates' => [[
                        'content' => ['parts' => [['text' => json_encode([
                            'angles' => [
                                ['title' => 'Fajar di Lembah Cahaya', 'perspective' => 'Dramatis', 'hook' => 'Tahukah kamu...'],
                            ],
                        ])]]],
                    ]],
                ], 200);
            }

            if (in_array('scenes', $required, true)) {
                return Http::response([
                    'candidates' => [[
                        'content' => ['parts' => [['text' => json_encode([
                            'scenes' => [
                                [
                                    'title' => 'Pembukaan Fajar',
                                    'narration' => str_repeat('Kisah inspiratif pagi hari tentang semangat belajar tanpa menyerah. ', 4),
                                    'emotion_note' => 'Hangat',
                                    'shots' => [
                                        ['title' => 'Shot 1', 'image_prompt' => 'Sunrise over misty valley, cinematic'],
                                        ['title' => 'Shot 2', 'image_prompt' => 'Student opening notebook on wooden desk'],
                                    ],
                                ],
                            ],
                            'seo_description' => 'Video inspiratif pagi hari.',
                            'seo_tags' => ['Inspirasi', 'SinemaStudio'],
                        ])]]],
                    ]],
                ], 200);
            }

            return Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => json_encode([
                        'title' => 'Kisah Semangat Pagi',
                        'narration' => str_repeat('Di pagi hari yang cerah, seorang anak berjalan menuju sekolah sambil membawa cita-cita besar. ', 6),
                    ])]]],
                ]],
            ], 200);
        },
        'https://api.cloudflare.com/*' => Http::response([
            'success' => true,
            'result' => ['image' => base64_encode($pngBytes)],
        ], 200),
    ]);
}

it('creates 7-day schedule, runs voice review workflow, and isolates schedules across users', function () {
    $this->seed(DatabaseSeeder::class);
    fakeAutopilotProviders(makeNonSilentPcm(), makeTinyPngBytes());

    $owner = User::factory()->create(['credit_balance' => 10, 'phone_wa' => '628111111111']);
    $otherUser = User::factory()->create(['credit_balance' => 10]);
    app(ApiKeyService::class)->store($owner, ApiKeyProvider::Gemini, ['api_key' => 'AIzaAutopilotKey000001']);

    $voice = Voice::query()->firstOrFail();

    // Create 7-day schedule with start_now = true, review-first mode (auto_render = false)
    $topics = [];
    for ($d = 1; $d <= 7; $d++) {
        $topics[] = ['topic' => "Episode Hikmah Hari Ke-{$d}"];
    }

    $res = $this->actingAs($owner)->postJson('/api/autopilot/schedules', [
        'title' => 'Jadwal 7 Hari Hikmah',
        'window_days' => 7,
        'start_date' => now('Asia/Jakarta')->toDateString(),
        'daily_time' => '08:00',
        'project_type' => 'voice',
        'duration_minutes' => 1.0,
        'aspect_ratio' => '9:16',
        'language_code' => 'id',
        'voice_id' => $voice->id,
        'auto_render' => false,
        'use_credit_if_quota_empty' => false,
        'start_now' => true,
        'items' => $topics,
    ])->assertCreated();

    $scheduleUuid = (string) $res->json('schedule.uuid');
    $schedule = ContentSchedule::query()->where('uuid', $scheduleUuid)->firstOrFail();
    expect($schedule->items()->count())->toBe(7);

    // Cross-user isolation
    $this->actingAs($otherUser)->postJson("/api/autopilot/schedules/{$scheduleUuid}/run-now")->assertForbidden();
    $this->actingAs($otherUser)->deleteJson("/api/autopilot/schedules/{$scheduleUuid}")->assertForbidden();

    // Since Queue default connection runs sync in tests and auto_render=false, items ran sequentially up to awaiting_review
    $firstItem = ContentScheduleItem::query()
        ->where('schedule_id', $schedule->id)
        ->orderBy('position')
        ->firstOrFail();

    expect($firstItem->status)->toBe(ScheduleItemStatus::AwaitingReview, (string) $firstItem->error_message)
        ->and($firstItem->qa_report['passed'] ?? false)->toBeTrue()
        ->and($firstItem->qa_report['score'] ?? 0)->toBe(100)
        ->and($firstItem->outputAsset)->not->toBeNull();

    // Approve reviewed Voice item -> marks ready
    $this->actingAs($owner)
        ->postJson("/api/autopilot/items/{$firstItem->uuid}/approve-render")
        ->assertOk()
        ->assertJsonPath('item.status', 'ready');

    expect($firstItem->fresh()->status)->toBe(ScheduleItemStatus::Ready);
});

it('runs full Video AI autopilot pipeline with QA and real FFmpeg MP4 render plus quota gate', function () {
    $ffmpegBin = (string) config('studio.render.ffmpeg_bin', 'ffmpeg');
    $probe = new Process([$ffmpegBin, '-version']);
    $probe->run();
    if (! $probe->isSuccessful()) {
        $this->markTestSkipped('FFmpeg binary not available in test environment.');
    }

    $this->seed(DatabaseSeeder::class);
    fakeAutopilotProviders(makeNonSilentPcm(24000), makeTinyPngBytes());

    $owner = User::factory()->create(['credit_balance' => 20]);
    app(ApiKeyService::class)->store($owner, ApiKeyProvider::Gemini, ['api_key' => 'AIzaAutopilotVideoKey01']);
    app(ApiKeyService::class)->store($owner, ApiKeyProvider::Cloudflare, [
        'account_id' => 'cf-auto-acc-01',
        'api_token' => 'cf-auto-token-01',
    ]);

    $voice = Voice::query()->firstOrFail();
    $niche = Niche::query()->firstOrFail();
    $style = VisualStyle::query()->firstOrFail();

    // Create a 3-item Video AI auto-render schedule (2 free/day, 3rd item hits awaiting_quota!)
    $res = $this->actingAs($owner)->postJson('/api/autopilot/schedules', [
        'title' => 'Autopilot Video AI 3 Hari',
        'window_days' => 3,
        'start_date' => now('Asia/Jakarta')->toDateString(),
        'daily_time' => '09:00',
        'project_type' => 'video',
        'duration_minutes' => 1.0,
        'aspect_ratio' => '9:16',
        'language_code' => 'id',
        'niche_id' => $niche->id,
        'visual_style_id' => $style->id,
        'voice_id' => $voice->id,
        'auto_render' => true,
        'use_credit_if_quota_empty' => false,
        'start_now' => true,
        'items' => [
            ['topic' => 'Fakta Cahaya Fajar Pertama'],
            ['topic' => 'Rahasia Embun Pagi di Hutan'],
            ['topic' => 'Kisah Burung Kecil dan Sungai'],
        ],
    ])->assertCreated();

    $items = ContentScheduleItem::query()
        ->where('user_id', $owner->id)
        ->orderBy('position')
        ->get();

    // Items 1 & 2 used daily 2x free quota and rendered real MP4 via FFmpeg; Item 3 paused safely at awaiting_quota without touching credits!
    expect($items[0]->status)->toBe(ScheduleItemStatus::Ready, (string) $items[0]->error_message)
        ->and(pathinfo((string) ($items[0]->outputAsset?->path ?? ''), PATHINFO_EXTENSION))->toBe('mp4')
        ->and($items[1]->status)->toBe(ScheduleItemStatus::Ready)
        ->and($items[2]->status)->toBe(ScheduleItemStatus::AwaitingQuota)
        ->and($owner->fresh()->credit_balance)->toBe(20);

    // User approves item #3 with allow_credit_fallback=true -> deducts 14 credits and renders MP4 cleanly!
    $this->actingAs($owner)
        ->postJson("/api/autopilot/items/{$items[2]->uuid}/approve-render", ['allow_credit_fallback' => true])
        ->assertOk();

    expect($items[2]->fresh()->status)->toBe(ScheduleItemStatus::Ready)
        ->and(pathinfo((string) ($items[2]->fresh()->outputAsset?->path ?? ''), PATHINFO_EXTENSION))->toBe('mp4')
        ->and($owner->fresh()->credit_balance)->toBe(6);
});

it('flags silent WAV files during QA inspection instead of falsely passing', function () {
    $this->seed(DatabaseSeeder::class);
    $user = User::factory()->create();

    $silentPcm = str_repeat("\x00\x00", 24000);
    $wav = 'RIFF'.pack('V', 36 + strlen($silentPcm)).'WAVEfmt '.pack('V', 16).pack('v', 1).pack('v', 1)
        .pack('V', 24000).pack('V', 48000).pack('v', 2).pack('v', 16).'data'.pack('V', strlen($silentPcm)).$silentPcm;

    $asset = app(App\Services\Studio\AssetService::class)->storeBytes(
        user: $user,
        bytes: $wav,
        kind: App\Enums\AssetKind::Audio,
        source: App\Enums\AssetSource::Tts,
        mime: 'audio/wav',
        extension: 'wav',
        durationMs: 1000,
    );

    $project = App\Models\Project::query()->create([
        'user_id' => $user->id,
        'type' => App\Enums\ProjectType::Voice,
        'title' => 'Silent Check',
        'language_code' => 'id',
        'duration_minutes' => 1.0,
        'render_settings' => [
            'voice_script' => str_repeat('Kata narasi uji QA suara hening. ', 8),
            'voice_audio_asset_uuid' => $asset->uuid,
        ],
    ]);

    $qa = app(App\Services\Autopilot\AutopilotQualityService::class)->inspect($project);

    expect($qa['passed'])->toBeFalse()
        ->and($qa['score'])->toBe(50);
});

it('resumes failed video item in-place without regenerating completed VO or shot images via retry-failed', function () {
    $this->seed(DatabaseSeeder::class);

    $pcm = makeNonSilentPcm(24000);
    $wav = 'RIFF'.pack('V', 36 + strlen($pcm)).'WAVEfmt '.pack('V', 16).pack('v', 1).pack('v', 1)
        .pack('V', 24000).pack('V', 48000).pack('v', 2).pack('v', 16).'data'.pack('V', strlen($pcm)).$pcm;
    $png = makeTinyPngBytes();

    fakeAutopilotProviders($pcm, $png);

    $owner = User::factory()->create(['credit_balance' => 10]);
    $otherUser = User::factory()->create(['credit_balance' => 10]);

    app(ApiKeyService::class)->store($owner, ApiKeyProvider::Gemini, ['api_key' => 'AIzaResumeGeminiKey01']);
    app(ApiKeyService::class)->store($owner, ApiKeyProvider::Cloudflare, [
        'account_id' => 'cf-resume-acc-01',
        'api_token' => 'cf-resume-token-01',
    ]);

    $voice = Voice::query()->firstOrFail();
    $niche = Niche::query()->firstOrFail();
    $style = VisualStyle::query()->firstOrFail();
    $assetService = app(App\Services\Studio\AssetService::class);

    $vo1 = $assetService->storeBytes($owner, $wav, App\Enums\AssetKind::Audio, App\Enums\AssetSource::Tts, 'audio/wav', 'wav', null, null, 1000);
    $vo2 = $assetService->storeBytes($owner, $wav, App\Enums\AssetKind::Audio, App\Enums\AssetSource::Tts, 'audio/wav', 'wav', null, null, 1000);

    $img1 = $assetService->storeBytes($owner, $png, App\Enums\AssetKind::Image, App\Enums\AssetSource::Cloudflare, 'image/png', 'png');
    $img2 = $assetService->storeBytes($owner, $png, App\Enums\AssetKind::Image, App\Enums\AssetSource::Cloudflare, 'image/png', 'png');
    $img3 = $assetService->storeBytes($owner, $png, App\Enums\AssetKind::Image, App\Enums\AssetSource::Cloudflare, 'image/png', 'png');

    $project = App\Models\Project::query()->create([
        'user_id' => $owner->id,
        'type' => App\Enums\ProjectType::Video,
        'title' => 'Kisah Malam Penuh Hikmah',
        'aspect_ratio' => '9:16',
        'language_code' => 'id',
        'duration_minutes' => 1.0,
        'niche_id' => $niche->id,
        'visual_style_id' => $style->id,
        'voice_id' => $voice->id,
        'status' => App\Enums\ProjectStatus::Assets,
    ]);

    $scene1 = App\Models\Scene::query()->create([
        'project_id' => $project->id,
        'position' => 1,
        'title' => 'Adegan 1',
        'narration' => str_repeat('Kisah penuh ketenangan jiwa di sepertiga malam. ', 3),
        'voice_asset_id' => $vo1->id,
        'voice_duration_ms' => 1000,
        'voice_status' => 'ready',
    ]);
    $scene2 = App\Models\Scene::query()->create([
        'project_id' => $project->id,
        'position' => 2,
        'title' => 'Adegan 2',
        'narration' => str_repeat('Doa tulus yang menenangkan hati dan pikiran. ', 3),
        'voice_asset_id' => $vo2->id,
        'voice_duration_ms' => 1000,
        'voice_status' => 'ready',
    ]);

    $shot1 = App\Models\Shot::query()->create([
        'scene_id' => $scene1->id,
        'position' => 1,
        'title' => 'Shot 1',
        'image_prompt' => 'Quiet night sky with stars',
        'image_prompt_en' => 'Quiet night sky with stars, cinematic',
        'image_asset_id' => $img1->id,
        'image_status' => 'ready',
    ]);
    $shot2 = App\Models\Shot::query()->create([
        'scene_id' => $scene1->id,
        'position' => 2,
        'title' => 'Shot 2',
        'image_prompt' => 'Lantern glowing softly inside wooden house',
        'image_prompt_en' => 'Lantern glowing softly inside wooden house, cinematic',
        'image_asset_id' => $img2->id,
        'image_status' => 'ready',
    ]);
    $shot3 = App\Models\Shot::query()->create([
        'scene_id' => $scene2->id,
        'position' => 1,
        'title' => 'Shot 3',
        'image_prompt' => 'Peaceful prayer rug near window at dawn',
        'image_prompt_en' => 'Peaceful prayer rug near window at dawn, cinematic',
        'image_asset_id' => $img3->id,
        'image_status' => 'ready',
    ]);
    $shot4Missing = App\Models\Shot::query()->create([
        'scene_id' => $scene2->id,
        'position' => 2,
        'title' => 'Shot 4',
        'image_prompt' => 'Warm sunrise light over calm village',
        'image_prompt_en' => 'Warm sunrise light over calm village, cinematic',
        'image_asset_id' => null,
        'image_status' => 'failed',
        'last_error' => 'Cloudflare exhausted earlier',
    ]);

    $schedule = ContentSchedule::query()->create([
        'user_id' => $owner->id,
        'title' => 'Jadwal Uji Smart Resume',
        'status' => App\Enums\ScheduleStatus::Active,
        'window_days' => 2,
        'auto_render' => false,
        'use_credit_if_quota_empty' => false,
        'aspect_ratio' => '9:16',
        'language_code' => 'id',
        'timezone' => 'Asia/Jakarta',
    ]);

    $failedItem = ContentScheduleItem::query()->create([
        'schedule_id' => $schedule->id,
        'user_id' => $owner->id,
        'position' => 1,
        'scheduled_for' => now('Asia/Jakarta')->subMinute(),
        'project_type' => App\Enums\ProjectType::Video,
        'topic' => 'Ketenangan Jiwa di Sepertiga Malam',
        'duration_minutes' => 1.0,
        'aspect_ratio' => '9:16',
        'language_code' => 'id',
        'niche_id' => $niche->id,
        'visual_style_id' => $style->id,
        'voice_id' => $voice->id,
        'auto_render' => false,
        'use_credit_if_quota_empty' => false,
        'project_id' => $project->id,
        'status' => ScheduleItemStatus::Failed,
        'current_step' => 'qa_failed',
        'error_message' => 'Gambar belum lengkap',
    ]);

    // Cross-user isolation
    $this->actingAs($otherUser)
        ->postJson("/api/autopilot/schedules/{$schedule->uuid}/retry-failed")
        ->assertForbidden();

    $recordedBeforeResume = count(Http::recorded());

    // Resume failed items cleanly via endpoint
    $this->actingAs($owner)
        ->postJson("/api/autopilot/schedules/{$schedule->uuid}/retry-failed")
        ->assertOk()
        ->assertJsonPath('resumed_count', 1);

    $failedItem->refresh();
    expect($failedItem->status)->toBe(ScheduleItemStatus::AwaitingReview, (string) $failedItem->error_message)
        ->and($failedItem->project_id)->toBe($project->id)
        ->and($failedItem->qa_report['passed'] ?? false)->toBeTrue()
        ->and($failedItem->qa_report['score'] ?? 0)->toBe(100);

    // Existing VO & first 3 shot images were preserved; only the 4th missing shot generated
    expect($scene1->fresh()->voice_asset_id)->toBe($vo1->id)
        ->and($scene2->fresh()->voice_asset_id)->toBe($vo2->id)
        ->and($shot1->fresh()->image_asset_id)->toBe($img1->id)
        ->and($shot2->fresh()->image_asset_id)->toBe($img2->id)
        ->and($shot3->fresh()->image_asset_id)->toBe($img3->id)
        ->and($shot4Missing->fresh()->image_asset_id)->not->toBeNull()
        ->and($shot4Missing->fresh()->image_status)->toBe('ready');

    // Verify Gemini script/TTS generateContent was NOT re-called and Cloudflare was called only once for the 1 missing shot
    $resumeHttpCalls = Http::recorded()->slice($recordedBeforeResume);
    $geminiContentCalls = $resumeHttpCalls->filter(fn ($pair) => str_contains($pair[0]->url(), ':generateContent'));
    $cloudflareImageCalls = $resumeHttpCalls->filter(fn ($pair) => str_contains($pair[0]->url(), '/ai/run/'));
    expect($geminiContentCalls)->toHaveCount(0)
        ->and($cloudflareImageCalls)->toHaveCount(1);

    // Calling retry-failed again when no failed items remain returns 422
    $this->actingAs($owner)
        ->postJson("/api/autopilot/schedules/{$schedule->uuid}/retry-failed")
        ->assertStatus(422);
});
