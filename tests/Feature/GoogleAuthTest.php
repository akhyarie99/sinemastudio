<?php

declare(strict_types=1);

use App\Enums\CreditReason;
use App\Models\CreditLedger;
use App\Models\User;
use App\Services\Auth\DeviceSessionService;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;

function mockGoogleUser(string $id = 'google-12345', string $email = 'kreator@contoh.test', string $name = 'Rina Kreator'): void
{
    $socialiteUser = new SocialiteUser();
    $socialiteUser->id = $id;
    $socialiteUser->email = $email;
    $socialiteUser->name = $name;
    $socialiteUser->avatar = 'https://example.test/avatar.png';

    Socialite::shouldReceive('driver')
        ->with('google')
        ->andReturnSelf();

    Socialite::shouldReceive('user')
        ->andReturn($socialiteUser);
}

it('creates a new user with signup credits and ledger on first Google login', function () {
    mockGoogleUser('google-new-1', 'baru@contoh.test', 'Kreator Baru');

    $response = $this->get('/auth/google/callback');

    $response->assertRedirect('/dashboard');
    $this->assertAuthenticated();

    $user = User::query()->where('email', 'baru@contoh.test')->firstOrFail();
    expect($user->credit_balance)->toBe((int) config('studio.credits.signup', 4))
        ->and($user->google_id)->toBe('google-new-1')
        ->and($user->preferences)->not->toBeNull();

    $ledger = CreditLedger::query()->where('user_id', $user->id)->get();
    expect($ledger)->toHaveCount(1)
        ->and($ledger->first()->reason)->toBe(CreditReason::Signup)
        ->and($ledger->first()->delta)->toBe((int) config('studio.credits.signup', 4))
        ->and($ledger->first()->balance_after)->toBe((int) config('studio.credits.signup', 4));
});

it('does not grant duplicate signup credits on subsequent Google logins', function () {
    $user = User::factory()->create([
        'google_id' => 'google-existing-1',
        'email' => 'lama@contoh.test',
        'credit_balance' => 10,
    ]);

    mockGoogleUser('google-existing-1', 'lama@contoh.test', 'Nama Diperbarui');

    $response = $this->get('/auth/google/callback');

    $response->assertRedirect('/dashboard');
    $user->refresh();
    expect($user->name)->toBe('Nama Diperbarui')
        ->and($user->credit_balance)->toBe(10);
});

it('blocks banned user during Google OAuth callback and via banned middleware', function () {
    $user = User::factory()->banned('Pelanggaran berulang')->create([
        'google_id' => 'google-banned-1',
        'email' => 'banned@contoh.test',
    ]);

    mockGoogleUser('google-banned-1', 'banned@contoh.test', 'User Banned');

    $callbackResponse = $this->get('/auth/google/callback');
    $callbackResponse->assertStatus(403);
    $this->assertGuest();

    // Also test middleware when an already authenticated user is banned
    $this->actingAs($user)
        ->get('/dashboard')
        ->assertStatus(403);

    $this->assertGuest();
});

it('revokes the oldest session when exceeding maximum 5 active devices', function () {
    $user = User::factory()->create([
        'google_id' => 'google-session-1',
        'email' => 'sesi@contoh.test',
    ]);

    mockGoogleUser('google-session-1', 'sesi@contoh.test', 'User Sesi');
    $loginResponse = $this->get('/auth/google/callback');
    $loginResponse->assertRedirect('/dashboard');

    $sessionCookie = $loginResponse->getCookie((string) config('session.cookie'), false);
    expect($sessionCookie)->not->toBeNull();

    $this->withCookie($sessionCookie->getName(), (string) $sessionCookie->getValue())
        ->get('/dashboard')
        ->assertOk();

    /** @var DeviceSessionService $service */
    $service = app(DeviceSessionService::class);
    $firstSessions = array_keys($service->activeSessions($user));
    expect($firstSessions)->toHaveCount(1);
    $firstSessionId = $firstSessions[0];

    // 4 more devices log in (total 5)
    $service->register($user, 'sess-2');
    $service->register($user, 'sess-3');
    $service->register($user, 'sess-4');
    $service->register($user, 'sess-5');

    expect($service->isRevoked($firstSessionId))->toBeFalse()
        ->and($service->activeSessions($user))->toHaveCount(5);

    // 6th device logs in -> evicts the 1st device session
    $service->register($user, 'sess-6');

    expect($service->isRevoked($firstSessionId))->toBeTrue()
        ->and($service->isRevoked('sess-6'))->toBeFalse()
        ->and($service->activeSessions($user))->toHaveCount(5)
        ->and($service->activeSessions($user))->not->toHaveKey($firstSessionId);

    // Next request from device #1 carrying its session cookie is rejected and logged out
    \Illuminate\Support\Facades\Auth::forgetGuards();
    $this->withCookie($sessionCookie->getName(), $firstSessionId)
        ->get('/dashboard')
        ->assertRedirect('/');
    $this->assertGuest();
});

it('logs out and removes the device session on POST /logout', function () {
    $user = User::factory()->create([
        'google_id' => 'google-logout-1',
        'email' => 'logout@contoh.test',
    ]);

    mockGoogleUser('google-logout-1', 'logout@contoh.test', 'User Logout');
    $this->get('/auth/google/callback')->assertRedirect('/dashboard');

    /** @var DeviceSessionService $service */
    $service = app(DeviceSessionService::class);
    $sessions = array_keys($service->activeSessions($user));
    expect($sessions)->toHaveCount(1);

    $this->withCookie((string) config('session.cookie'), $sessions[0])
        ->post('/logout')
        ->assertRedirect('/');
    $this->assertGuest();
    expect($service->activeSessions($user))->toHaveCount(0);
});

it('sends welcome email and admin WA alert on first Google signup, and sends WA when phone is saved', function () {
    \Illuminate\Support\Facades\Mail::fake();
    config([
        'services.wa_responder.base_url' => 'https://crm.waresponder.com/api/v1',
        'services.wa_responder.token' => 'test-wa-token',
        'services.wa_responder.admin_phone' => '6282323026919',
    ]);
    \Illuminate\Support\Facades\Http::fake([
        'https://crm.waresponder.com/api/v1/*' => \Illuminate\Support\Facades\Http::response(['success' => true], 200),
    ]);

    mockGoogleUser('google-notif-1', 'pendaftar@gmail.com', 'Kreator Notif');
    $this->get('/auth/google/callback')->assertRedirect('/dashboard');

    \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\WelcomeCreatorMail::class, function ($mail) {
        return $mail->hasTo('pendaftar@gmail.com');
    });

    \Illuminate\Support\Facades\Http::assertSent(function ($request) {
        return str_contains($request->url(), 'crm.waresponder.com/api/v1/messages/send')
            && $request['phone'] === '6282323026919';
    });

    $user = User::query()->where('email', 'pendaftar@gmail.com')->firstOrFail();
    $this->actingAs($user)
        ->postJson('/api/account/phone-wa', [
            'name' => 'Kreator Terkonfirmasi',
            'phone_wa' => '081234567890',
        ])
        ->assertOk()
        ->assertJsonPath('phone_wa', '6281234567890')
        ->assertJsonPath('name', 'Kreator Terkonfirmasi');

    expect($user->fresh()->phone_wa)->toBe('6281234567890')
        ->and($user->fresh()->name)->toBe('Kreator Terkonfirmasi');
    \Illuminate\Support\Facades\Http::assertSent(function ($request) {
        return str_contains($request->url(), 'crm.waresponder.com/api/v1/messages/send')
            && $request['phone'] === '6281234567890';
    });
});
