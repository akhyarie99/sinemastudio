<?php

declare(strict_types=1);

use App\Enums\CreditReason;
use App\Models\Project;
use App\Models\TopupOrder;
use App\Models\User;
use App\Services\Credits\CreditService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

it('grants 2 free renders per WIB day, charges 14 credits on the 3rd, and resets at 00:00 WIB', function () {
    $this->seed(DatabaseSeeder::class);

    $user = User::factory()->create(['credit_balance' => 0]);
    app(CreditService::class)->adjust($user, 20, CreditReason::Topup);
    $project = Project::query()->create([
        'user_id' => $user->id,
        'type' => 'video',
        'title' => 'Video Uji Render',
    ]);

    // 1st free render
    $auth1 = $this->actingAs($user)->postJson('/api/render/authorize', ['project_uuid' => $project->uuid])
        ->assertOk()
        ->assertJsonPath('free_left', 2)
        ->assertJsonPath('cost', 0);

    $this->actingAs($user)->postJson('/api/render/complete', [
        'authorize_token' => $auth1->json('authorize_token'),
        'output_aspect' => '16:9',
        'duration_ms' => 10000,
    ])->assertOk()->assertJsonPath('credit_balance', 20);

    // 2nd free render
    $auth2 = $this->actingAs($user)->postJson('/api/render/authorize', ['project_uuid' => $project->uuid])
        ->assertOk()
        ->assertJsonPath('free_left', 1)
        ->assertJsonPath('cost', 0);

    $this->actingAs($user)->postJson('/api/render/complete', [
        'authorize_token' => $auth2->json('authorize_token'),
        'output_aspect' => '16:9',
        'duration_ms' => 10000,
    ])->assertOk()->assertJsonPath('credit_balance', 20);

    // 3rd render costs 14 credits
    $auth3 = $this->actingAs($user)->postJson('/api/render/authorize', ['project_uuid' => $project->uuid])
        ->assertOk()
        ->assertJsonPath('free_left', 0)
        ->assertJsonPath('cost', 14);

    $this->actingAs($user)->postJson('/api/render/complete', [
        'authorize_token' => $auth3->json('authorize_token'),
        'output_aspect' => '16:9',
        'duration_ms' => 10000,
    ])->assertOk()->assertJsonPath('credit_balance', 6);

    // Travel to next WIB day -> free quota resets to 2!
    Carbon::setTestNow(Carbon::now('Asia/Jakarta')->addDay()->startOfDay()->addMinutes(5));
    $this->actingAs($user)->postJson('/api/render/authorize', ['project_uuid' => $project->uuid])
        ->assertOk()
        ->assertJsonPath('free_left', 2)
        ->assertJsonPath('cost', 0);
    Carbon::setTestNow();
});

it('rejects expired render authorize tokens and handles project render guarantee', function () {
    $this->seed(DatabaseSeeder::class);

    $user = User::factory()->create(['credit_balance' => 0]);
    app(CreditService::class)->adjust($user, 20, CreditReason::Topup);
    $project = Project::query()->create([
        'user_id' => $user->id,
        'type' => 'video',
        'title' => 'Video Garansi',
    ]);

    $auth = $this->actingAs($user)->postJson('/api/render/authorize', ['project_uuid' => $project->uuid])
        ->assertOk();
    $token = (string) $auth->json('authorize_token');

    // Travel 31 minutes into the future -> token expired
    Carbon::setTestNow(now()->addMinutes(31));
    $this->actingAs($user)->postJson('/api/render/complete', [
        'authorize_token' => $token,
        'output_aspect' => '16:9',
        'duration_ms' => 5000,
    ])->assertStatus(403);
    Carbon::setTestNow();

    // Buy render guarantee (14 credits)
    $this->actingAs($user)->postJson("/api/projects/{$project->uuid}/render-guarantee")
        ->assertOk()
        ->assertJsonPath('has_guarantee', true)
        ->assertJsonPath('credit_balance', 6);

    $this->actingAs($user)->get("/projects/{$project->uuid}/merger")->assertOk();
});

it('creates Midtrans topup order, verifies webhook signature, and keeps duplicate webhooks idempotent', function () {
    $this->seed(DatabaseSeeder::class);
    config(['services.midtrans.server_key' => 'SB-Mid-server-test-key']);

    Http::fake([
        'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
            'token' => 'snap-tok-1',
            'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-tok-1',
        ], 201),
    ]);

    $user = User::factory()->create(['credit_balance' => 0]);

    $orderRes = $this->actingAs($user)
        ->postJson('/api/topups', ['package_slug' => 'starter'])
        ->assertCreated()
        ->assertJsonPath('payment_url', 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-tok-1');

    $gatewayRef = (string) $orderRes->json('order.gateway_ref');
    $gross = '44000.00';
    $statusCode = '200';

    // Invalid signature -> 403
    $this->postJson('/webhooks/midtrans', [
        'order_id' => $gatewayRef,
        'status_code' => $statusCode,
        'gross_amount' => $gross,
        'transaction_status' => 'settlement',
        'signature_key' => 'invalid-signature',
    ])->assertForbidden();

    expect($user->fresh()->credit_balance)->toBe(0);

    // Valid signature -> credits added once
    $validSig = hash('sha512', $gatewayRef.$statusCode.$gross.'SB-Mid-server-test-key');
    $webhookPayload = [
        'order_id' => $gatewayRef,
        'status_code' => $statusCode,
        'gross_amount' => $gross,
        'transaction_status' => 'settlement',
        'payment_type' => 'qris',
        'signature_key' => $validSig,
    ];

    $this->postJson('/webhooks/midtrans', $webhookPayload)->assertOk()->assertJsonPath('order_status', 'paid');
    expect($user->fresh()->credit_balance)->toBe(250);

    // Duplicate webhook -> idempotent, still 250
    $this->postJson('/webhooks/midtrans', $webhookPayload)->assertOk();
    expect($user->fresh()->credit_balance)->toBe(250)
        ->and(TopupOrder::query()->where('gateway_ref', $gatewayRef)->firstOrFail()->status)->toBe('paid');
});
