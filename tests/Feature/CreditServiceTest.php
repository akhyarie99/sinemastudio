<?php

declare(strict_types=1);

use App\Enums\CreditReason;
use App\Exceptions\InsufficientCreditsException;
use App\Models\CreditLedger;
use App\Models\User;
use App\Services\Credits\CreditService;
use Illuminate\Support\Facades\DB;

it('charges, refunds, and adjusts credits while keeping ledger and balance consistent', function () {
    /** @var CreditService $service */
    $service = app(CreditService::class);
    $user = User::factory()->create(['credit_balance' => 0]);

    $service->grantSignupBonus($user);
    expect($user->fresh()->credit_balance)->toBe(4);

    $service->adjust($user, 20, CreditReason::Topup, note: 'Top up uji');
    expect($user->fresh()->credit_balance)->toBe(24);

    $service->charge($user, 16, CreditReason::VideoAi, idempotencyKey: 'job-video-1', refType: 'shot', refId: 10);
    expect($user->fresh()->credit_balance)->toBe(8);

    // Duplicate charge with same idempotency_key must not deduct twice
    $service->charge($user, 16, CreditReason::VideoAi, idempotencyKey: 'job-video-1', refType: 'shot', refId: 10);
    expect($user->fresh()->credit_balance)->toBe(8);

    // Refund restores balance
    $service->refund($user, 16, idempotencyKey: 'refund-video-1', refType: 'shot', refId: 10);
    expect($user->fresh()->credit_balance)->toBe(24);

    expect($service->reconcile()['mismatches'])->toBeEmpty();
});

it('rejects charge when balance is insufficient without mutating ledger', function () {
    /** @var CreditService $service */
    $service = app(CreditService::class);
    $user = User::factory()->create(['credit_balance' => 0]);
    $service->grantSignupBonus($user);

    expect(fn () => $service->charge($user, 14, CreditReason::RenderExtra))
        ->toThrow(InsufficientCreditsException::class);

    expect($user->fresh()->credit_balance)->toBe(4)
        ->and(CreditLedger::query()->where('user_id', $user->id)->count())->toBe(1);
});

it('runs credits:reconcile command and detects balance mismatch', function () {
    /** @var CreditService $service */
    $service = app(CreditService::class);
    $user = User::factory()->create(['credit_balance' => 0]);
    $service->grantSignupBonus($user);

    $this->artisan('credits:reconcile')->assertExitCode(0);

    // Simulate out-of-band tampering (forbidden in production, tested for reconcile detection)
    DB::table('users')->where('id', $user->id)->update(['credit_balance' => 999]);

    $this->artisan('credits:reconcile')->assertExitCode(1);
});

it('returns authenticated user credit balance and ledger via GET /api/credits', function () {
    /** @var CreditService $service */
    $service = app(CreditService::class);
    $user = User::factory()->create(['credit_balance' => 0]);
    $service->grantSignupBonus($user);

    $this->actingAs($user)
        ->getJson('/api/credits')
        ->assertOk()
        ->assertJsonPath('credit_balance', 4)
        ->assertJsonCount(1, 'ledger');
});
