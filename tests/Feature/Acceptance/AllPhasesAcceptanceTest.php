<?php

declare(strict_types=1);

use App\Enums\ApiKeyProvider;
use App\Enums\ApiKeyStatus;
use App\Enums\CreditReason;
use App\Models\CreditLedger;
use App\Models\GenerationJob;
use App\Models\Project;
use App\Models\Scene;
use App\Models\Shot;
use App\Models\TopupOrder;
use App\Models\User;
use App\Services\Credits\CreditService;
use App\Services\Keys\ApiKeyService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

function tPngBytes(): string
{
    $img = imagecreatetruecolor(64, 64);
    ob_start();
    imagepng($img);
    imagedestroy($img);

    return (string) ob_get_clean();
}

it('T05_angle_sukses_menghasilkan_3_kartu_valid_skema_dan_job_succeeded', function () {
    $this->seed(DatabaseSeeder::class);
    Http::fake([
        'https://generativelanguage.googleapis.com/v1beta/models?*' => Http::response(['models' => []], 200),
        'https://generativelanguage.googleapis.com/v1beta/models/*:generateContent*' => Http::response([
            'candidates' => [[
                'content' => ['parts' => [['text' => json_encode([
                    'angles' => [
                        ['title' => 'Angle 1', 'perspective' => 'Sudut 1', 'hook' => 'Hook 1'],
                        ['title' => 'Angle 2', 'perspective' => 'Sudut 2', 'hook' => 'Hook 2'],
                        ['title' => 'Angle 3', 'perspective' => 'Sudut 3', 'hook' => 'Hook 3'],
                    ],
                ])]]],
            ]],
        ], 200),
    ]);

    $user = User::factory()->create();
    app(ApiKeyService::class)->store($user, ApiKeyProvider::Gemini, ['api_key' => 'AIzaT05GeminiKey00000001']);
    $project = Project::query()->create(['user_id' => $user->id, 'type' => 'video', 'title' => 'T05']);

    $jobUuid = $this->actingAs($user)
        ->postJson("/api/projects/{$project->uuid}/angles", ['topic' => 'Sejarah Nusantara', 'language_code' => 'id'])
        ->assertStatus(202)
        ->json('job.uuid');

    $this->actingAs($user)->getJson("/api/jobs/{$jobUuid}")
        ->assertOk()
        ->assertJsonPath('status', 'succeeded')
        ->assertJsonCount(3, 'result.angles');
});

it('T06_naskah_10_menit_menghasilkan_12_sampai_20_adegan_x_4_shot_tanpa_judul_duplikat', function () {
    $this->seed(DatabaseSeeder::class);
    Http::fake([
        'https://generativelanguage.googleapis.com/v1beta/models?*' => Http::response(['models' => []], 200),
        'https://generativelanguage.googleapis.com/v1beta/models/*:generateContent*' => function ($request) {
            $text = (string) ($request->data()['contents'][0]['parts'][0]['text'] ?? '');
            if (str_contains($text, 'Batch: tulis tepat')) {
                preg_match('/\((\d+)–(\d+)\)/', $text, $m);
                $from = (int) ($m[1] ?? 1);
                $to = (int) ($m[2] ?? 6);
                $scenes = [];
                for ($i = $from; $i <= $to; $i++) {
                    $scenes[] = [
                        'index' => $i,
                        'title' => 'Judul Sama', // sengaja duplikat untuk menguji dedup
                        'narration' => "Narasi {$i}",
                        'shots' => [
                            ['title' => 'S1', 'visual_prompt' => 'Prompt 1'],
                            ['title' => 'S2', 'visual_prompt' => 'Prompt 2'],
                            ['title' => 'S3', 'visual_prompt' => 'Prompt 3'],
                            ['title' => 'S4', 'visual_prompt' => 'Prompt 4'],
                        ],
                    ];
                }

                return Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode(['scenes' => $scenes])]]]]]], 200);
            }

            return Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode([
                'titles' => ['J1', 'J2', 'J3'], 'description' => 'Desc', 'hashtags' => ['#a'], 'thumbnail_prompt' => 'Thumb',
            ])]]]]]], 200);
        },
    ]);

    $user = User::factory()->create();
    app(ApiKeyService::class)->store($user, ApiKeyProvider::Gemini, ['api_key' => 'AIzaT06GeminiKey00000001']);
    $project = Project::query()->create(['user_id' => $user->id, 'type' => 'video', 'title' => 'T06']);

    $jobUuid = $this->actingAs($user)
        ->postJson("/api/projects/{$project->uuid}/script", ['angle_index' => 0, 'duration_minutes' => 10])
        ->assertStatus(202)
        ->json('job.uuid');

    $this->actingAs($user)->getJson("/api/jobs/{$jobUuid}")->assertOk()->assertJsonPath('status', 'succeeded');

    $scenes = $project->scenes()->with('shots')->get();
    expect($scenes->count())->toBeGreaterThanOrEqual(12)
        ->and($scenes->count())->toBeLessThanOrEqual(20)
        ->and($scenes->pluck('title')->unique()->count())->toBe($scenes->count());

    foreach ($scenes as $sc) {
        expect($sc->shots)->toHaveCount(4);
    }
});

it('T07_terapkan_dna_dua_kali_tidak_menumpuk_character_lock', function () {
    $user = User::factory()->create();
    $project = Project::query()->create(['user_id' => $user->id, 'type' => 'video', 'title' => 'T07']);
    $scene = Scene::query()->create(['project_id' => $project->id, 'position' => 1, 'title' => 'S1', 'narration' => 'N']);
    $shot = Shot::query()->create(['scene_id' => $scene->id, 'position' => 1, 'title' => 'Sh1', 'image_prompt' => 'Pasar tradisional']);

    $payload = ['name' => 'Raka', 'clothing' => 'jaket cokelat'];
    $this->actingAs($user)->postJson("/api/projects/{$project->uuid}/character-dna", $payload)->assertOk();
    $this->actingAs($user)->postJson("/api/projects/{$project->uuid}/character-dna", $payload)->assertOk();

    expect(substr_count($shot->fresh()->image_prompt, '[CHARACTER LOCK:'))->toBe(1);
});

it('T08_dan_T09_batch_rotasi_key_429_item_gagal_tidak_menghentikan_batch_dan_sse_tersinkron', function () {
    $this->seed(DatabaseSeeder::class);
    $cfCall = 0;

    Http::fake([
        'https://generativelanguage.googleapis.com/v1beta/models/*:generateContent*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode(['prompt_en' => 'mountain view, no text, no watermark, no logo'])]]]]],
        ], 200),
        'https://generativelanguage.googleapis.com/*' => Http::response(['models' => []], 200),
        'https://api.cloudflare.com/*' => function () use (&$cfCall) {
            $cfCall++;
            if ($cfCall <= 2) {
                return Http::response(['result' => ['image' => base64_encode(tPngBytes())]], 200); // verify 2 keys
            }
            if ($cfCall === 3) {
                return Http::response(['error' => 'quota'], 429); // key #1 hits 429
            }
            if ($cfCall === 4) {
                return Http::response(['result' => ['image' => base64_encode(tPngBytes())]], 200); // key #2 succeeds for shot 1
            }

            return Http::response(['error' => 'server fail'], 500); // shot 2 fails without stopping batch
        },
    ]);

    $user = User::factory()->create();
    /** @var ApiKeyService $keys */
    $keys = app(ApiKeyService::class);
    $keys->store($user, ApiKeyProvider::Gemini, ['api_key' => 'AIzaT08GeminiKey00000001']);
    $cf1 = $keys->store($user, ApiKeyProvider::Cloudflare, ['account_id' => 'a1', 'api_token' => 't1-11111111']);
    $keys->store($user, ApiKeyProvider::Cloudflare, ['account_id' => 'a2', 'api_token' => 't2-22222222']);

    $project = Project::query()->create(['user_id' => $user->id, 'type' => 'video', 'title' => 'T08']);
    $scene = Scene::query()->create(['project_id' => $project->id, 'position' => 1, 'title' => 'S1', 'narration' => 'N']);
    $s1 = Shot::query()->create(['scene_id' => $scene->id, 'position' => 1, 'title' => 'Sh1', 'image_prompt' => 'Gunung']);
    $s2 = Shot::query()->create(['scene_id' => $scene->id, 'position' => 2, 'title' => 'Sh2', 'image_prompt' => 'Laut']);

    $batchUuid = $this->actingAs($user)->postJson("/api/projects/{$project->uuid}/batches", [
        'scene_voice_ids' => [],
        'shot_image_ids' => [$s1->id, $s2->id],
        'gap_seconds' => 5,
    ])->assertStatus(202)->json('batch.uuid');

    expect($cf1->fresh()->status)->toBe(ApiKeyStatus::Cooldown)
        ->and($s1->fresh()->image_status)->toBe('ready')
        ->and($s2->fresh()->image_status)->toBe('failed');

    // T-09: Reopening tab syncs progress via SSE
    $sse = $this->actingAs($user)->get("/api/batches/{$batchUuid}/stream?once=1");
    $sse->assertOk();
    expect($sse->streamedContent())->toContain('"done":1')
        ->and($sse->streamedContent())->toContain('"failed":1');
});

it('T10_pro_image_kredit_tidak_cukup_402_tanpa_request_provider', function () {
    $this->seed(DatabaseSeeder::class);
    config(['services.kie.api_key' => 'kie-test']);
    Http::fake();

    $user = User::factory()->create(['credit_balance' => 0]);
    $project = Project::query()->create(['user_id' => $user->id, 'type' => 'video', 'title' => 'T10']);
    $scene = Scene::query()->create(['project_id' => $project->id, 'position' => 1, 'title' => 'S1', 'narration' => 'N']);
    $shot = Shot::query()->create(['scene_id' => $scene->id, 'position' => 1, 'title' => 'Sh1', 'image_prompt' => 'Kota']);

    $this->actingAs($user)->postJson("/api/shots/{$shot->id}/image", ['route' => 'pro'])
        ->assertStatus(402)
        ->assertJsonPath('code', 'INSUFFICIENT_CREDITS');
    Http::assertNothingSent();
});

it('T12_pro_image_idempotensi_klik_ganda_potong_1_kali', function () {
    $this->seed(DatabaseSeeder::class);
    config(['services.kie.api_key' => 'kie-test']);
    Carbon::setTestNow(Carbon::parse('2026-12-07 11:00:10'));
    Http::fake([
        'https://api.kie.ai/*' => Http::response(['data' => ['image_base64' => base64_encode(tPngBytes())]], 200),
    ]);

    $user = User::factory()->create(['credit_balance' => 0]);
    app(CreditService::class)->adjust($user, 20, CreditReason::Topup);
    $project = Project::query()->create(['user_id' => $user->id, 'type' => 'video', 'title' => 'T12']);
    $scene = Scene::query()->create(['project_id' => $project->id, 'position' => 1, 'title' => 'S1', 'narration' => 'N']);
    $shot = Shot::query()->create(['scene_id' => $scene->id, 'position' => 1, 'title' => 'Sh1', 'image_prompt' => 'Kota']);

    $j1 = $this->actingAs($user)->postJson("/api/shots/{$shot->id}/image", ['route' => 'pro'])->assertStatus(202)->json('job.uuid');
    $j2 = $this->actingAs($user)->postJson("/api/shots/{$shot->id}/image", ['route' => 'pro'])->assertStatus(202)->json('job.uuid');
    expect($j1)->toBe($j2)
        ->and($user->fresh()->credit_balance)->toBe(19)
        ->and(GenerationJob::query()->where('user_id', $user->id)->count())->toBe(1);

    Carbon::setTestNow();
});

it('T11_video_gagal_otomatis_refund_kredit_ke_ledger', function () {
    $this->seed(DatabaseSeeder::class);
    config(['services.kie.api_key' => 'kie-test']);
    Http::fake([
        'https://api.kie.ai/*' => Http::response(['error' => 'fail'], 500),
    ]);

    $user = User::factory()->create(['credit_balance' => 0]);
    app(CreditService::class)->adjust($user, 20, CreditReason::Topup);
    $project = Project::query()->create(['user_id' => $user->id, 'type' => 'video', 'title' => 'T11']);
    $scene = Scene::query()->create(['project_id' => $project->id, 'position' => 1, 'title' => 'S1', 'narration' => 'N']);
    $shot = Shot::query()->create(['scene_id' => $scene->id, 'position' => 1, 'title' => 'Sh1', 'image_prompt' => 'Kota']);

    $vJob = $this->actingAs($user)->postJson("/api/shots/{$shot->id}/video", ['model_slug' => 'bytedance-v1-pro-fast'])
        ->assertStatus(202)
        ->json('job.uuid');

    $this->actingAs($user)->getJson("/api/jobs/{$vJob}")->assertOk()->assertJsonPath('status', 'refunded');
    expect($user->fresh()->credit_balance)->toBe(20)
        ->and(CreditLedger::query()->where('user_id', $user->id)->where('reason', CreditReason::Refund)->exists())->toBeTrue();
});

it('T13_T14_kuota_render_harian_wib_dan_token_kadaluarsa', function () {
    $user = User::factory()->create(['credit_balance' => 0]);
    app(CreditService::class)->adjust($user, 34, CreditReason::Topup);
    $project = Project::query()->create(['user_id' => $user->id, 'type' => 'video', 'title' => 'T13-14']);

    for ($i = 0; $i < 2; $i++) {
        $tok = $this->actingAs($user)->postJson('/api/render/authorize', ['project_uuid' => $project->uuid])
            ->assertOk()->assertJsonPath('cost', 0)->json('authorize_token');
        $this->actingAs($user)->postJson('/api/render/complete', [
            'authorize_token' => $tok, 'output_aspect' => '16:9', 'duration_ms' => 5000,
        ])->assertOk();
    }

    $tok3 = $this->actingAs($user)->postJson('/api/render/authorize', ['project_uuid' => $project->uuid])
        ->assertOk()->assertJsonPath('cost', 14)->json('authorize_token');
    $this->actingAs($user)->postJson('/api/render/complete', [
        'authorize_token' => $tok3, 'output_aspect' => '16:9', 'duration_ms' => 5000,
    ])->assertOk()->assertJsonPath('credit_balance', 20);

    // T-14 expired token
    $tokExp = $this->actingAs($user)->postJson('/api/render/authorize', ['project_uuid' => $project->uuid])
        ->assertOk()->json('authorize_token');
    Carbon::setTestNow(now()->addMinutes(31));
    $this->actingAs($user)->postJson('/api/render/complete', [
        'authorize_token' => $tokExp, 'output_aspect' => '16:9', 'duration_ms' => 5000,
    ])->assertStatus(403);
    Carbon::setTestNow();
});

it('T15_T16_webhook_midtrans_duplikat_dan_signature_salah', function () {
    $this->seed(DatabaseSeeder::class);
    config(['services.midtrans.server_key' => 'srv-key-t15']);
    Http::fake(['https://app.sandbox.midtrans.com/*' => Http::response(['redirect_url' => 'https://pay.test/1'], 201)]);

    $user = User::factory()->create(['credit_balance' => 0]);
    $ref = (string) $this->actingAs($user)->postJson('/api/topups', ['package_slug' => 'starter'])
        ->assertCreated()->json('order.gateway_ref');

    // T-16 wrong signature
    $this->postJson('/webhooks/midtrans', [
        'order_id' => $ref, 'status_code' => '200', 'gross_amount' => '44000.00',
        'transaction_status' => 'settlement', 'signature_key' => 'wrong',
    ])->assertForbidden();
    expect($user->fresh()->credit_balance)->toBe(0);

    // T-15 duplicate valid webhook
    $sig = hash('sha512', $ref.'20044000.00srv-key-t15');
    $payload = [
        'order_id' => $ref, 'status_code' => '200', 'gross_amount' => '44000.00',
        'transaction_status' => 'settlement', 'signature_key' => $sig,
    ];
    $this->postJson('/webhooks/midtrans', $payload)->assertOk();
    $this->postJson('/webhooks/midtrans', $payload)->assertOk();
    expect($user->fresh()->credit_balance)->toBe(250)
        ->and(TopupOrder::query()->where('gateway_ref', $ref)->firstOrFail()->status)->toBe('paid');
});

it('T17_impor_json_membuang_properti_asing_dan_menghasilkan_proyek_valid', function () {
    $user = User::factory()->create();

    $res = $this->actingAs($user)->postJson('/api/projects/import', [
        'data' => [
            'unknown_root' => 'drop',
            'project' => [
                'type' => 'video',
                'title' => 'Proyek Impor Aman',
                'role' => 'admin',
                'credit_balance' => 99999,
            ],
            'scenes' => [[
                'position' => 1,
                'title' => 'Adegan 1',
                'narration' => 'Narasi',
                'evil_field' => true,
            ]],
        ],
    ])->assertCreated();

    expect($res->json('project.title'))->toBe('Proyek Impor Aman')
        ->and($user->fresh()->credit_balance)->toBe(0);
});
