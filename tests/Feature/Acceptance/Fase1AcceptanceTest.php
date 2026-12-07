<?php

declare(strict_types=1);

use App\Enums\ApiKeyProvider;
use App\Enums\CreditReason;
use App\Exceptions\ProviderKeyException;
use App\Models\CreditLedger;
use App\Models\User;
use App\Models\UserApiKey;
use App\Services\Credits\CreditService;
use App\Services\Keys\KeyPool;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;

it('T01_login_google_pengguna_baru_otomatis_mendapat_4_kredit_dan_ledger_signup', function () {
    $socialiteUser = new SocialiteUser();
    $socialiteUser->id = 't01-google-id';
    $socialiteUser->email = 't01@contoh.test';
    $socialiteUser->name = 'Pengguna T01';
    $socialiteUser->avatar = 'https://example.test/t01.png';

    Socialite::shouldReceive('driver')->with('google')->andReturnSelf();
    Socialite::shouldReceive('user')->andReturn($socialiteUser);

    $this->get('/auth/google/callback')->assertRedirect('/dashboard');

    $user = User::query()->where('email', 't01@contoh.test')->firstOrFail();
    $ledger = CreditLedger::query()->where('user_id', $user->id)->firstOrFail();

    expect($user->credit_balance)->toBe(4)
        ->and($ledger->reason)->toBe(CreditReason::Signup)
        ->and($ledger->delta)->toBe(4)
        ->and($ledger->balance_after)->toBe(4);
});

it('T02_simpan_key_gemini_tidak_valid_ditolak_dengan_pesan_ramah_dan_tidak_tersimpan', function () {
    Http::fake([
        'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'INVALID_ARGUMENT'], 400),
    ]);

    $user = User::factory()->create();

    $response = $this->actingAs($user)
        ->postJson('/api/keys/gemini', ['api_key' => 'AIzaInvalidT02Key123456']);

    $response->assertStatus(422)
        ->assertJsonPath('code', 'KEY_INVALID');

    expect($response->json('message'))->toContain('API key Gemini tidak valid')
        ->and(UserApiKey::query()->where('user_id', $user->id)->count())->toBe(0);
});

it('T03_simpan_11_key_ditolak_pada_key_ke_11', function () {
    Http::fake([
        'https://generativelanguage.googleapis.com/*' => Http::response(['models' => []], 200),
    ]);

    $user = User::factory()->create();

    for ($i = 1; $i <= 10; $i++) {
        $this->actingAs($user)
            ->postJson('/api/keys/gemini', ['api_key' => "AIzaT03Slot{$i}ValidKey000000"])
            ->assertCreated();
    }

    $this->actingAs($user)
        ->postJson('/api/keys/gemini', ['api_key' => 'AIzaT03Slot11ValidKey000000'])
        ->assertStatus(422)
        ->assertJsonPath('code', 'KEY_LIMIT_REACHED');

    expect(UserApiKey::query()->where('user_id', $user->id)->count())->toBe(10);
});

it('T04_tanpa_key_gemini_menolak_operasi_tanpa_memanggil_provider_dan_menampilkan_status_key_kosong', function () {
    Http::fake();

    $user = User::factory()->create(['credit_balance' => 4]);

    // Dashboard shell surfaces 0/10 Gemini keys so UI triggers key guidance modal
    $this->actingAs($user)
        ->get('/dashboard')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('auth.user.key_counts.gemini', 0));

    // KeyPool refuses to run without calling external provider
    /** @var KeyPool $pool */
    $pool = app(KeyPool::class);
    $called = false;

    expect(fn () => $pool->runWithRotation($user, ApiKeyProvider::Gemini, function () use (&$called): string {
        $called = true;

        return 'unreachable';
    }))->toThrow(ProviderKeyException::class);

    expect($called)->toBeFalse();
    Http::assertNothingSent();
});

it('T18_pengguna_a_tidak_dapat_mengakses_atau_menghapus_aset_key_pengguna_b', function () {
    Http::fake([
        'https://generativelanguage.googleapis.com/*' => Http::response(['models' => []], 200),
    ]);

    $userA = User::factory()->create();
    $userB = User::factory()->create();

    $created = $this->actingAs($userB)
        ->postJson('/api/keys/gemini', ['api_key' => 'AIzaT18OwnerBKey00000000']);
    $created->assertCreated();

    $keyBId = (int) $created->json('key.id');

    $this->actingAs($userA)
        ->deleteJson("/api/keys/gemini/{$keyBId}")
        ->assertForbidden();

    expect(UserApiKey::query()->find($keyBId))->not->toBeNull();
});

it('T19_rekonsiliasi_harian_memastikan_balance_sama_dengan_sum_ledger_untuk_semua_pengguna', function () {
    /** @var CreditService $creditService */
    $creditService = app(CreditService::class);

    $u1 = User::factory()->create(['credit_balance' => 0]);
    $u2 = User::factory()->create(['credit_balance' => 0]);

    $creditService->grantSignupBonus($u1); // +4 = 4
    $creditService->adjust($u1, 250, CreditReason::Topup); // +250 = 254
    $creditService->charge($u1, 16, CreditReason::VideoAi); // -16 = 238
    $creditService->refund($u1, 16); // +16 = 254

    $creditService->grantSignupBonus($u2); // +4 = 4
    $creditService->charge($u2, 1, CreditReason::ImagePro); // -1 = 3

    $result = $creditService->reconcile();
    expect($result['checked'])->toBe(2)
        ->and($result['mismatches'])->toBeEmpty();

    $this->artisan('credits:reconcile')->assertExitCode(0);
});
