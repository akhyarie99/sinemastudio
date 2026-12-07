<?php

declare(strict_types=1);

use App\Enums\ApiKeyProvider;
use App\Enums\ApiKeyStatus;
use App\Exceptions\ProviderKeyException;
use App\Models\User;
use App\Models\UserApiKey;
use App\Services\Keys\ApiKeyService;
use App\Services\Keys\KeyPool;
use Illuminate\Support\Facades\Http;

it('verifies, encrypts, masks, and stores a valid Gemini API key without exposing the secret', function () {
    Http::fake([
        'https://generativelanguage.googleapis.com/*' => Http::response(['models' => []], 200),
    ]);

    $user = User::factory()->create();
    $rawKey = 'AIzaSyTestExampleKey1234567890XVwg';

    $response = $this->actingAs($user)
        ->postJson('/api/keys/gemini', [
            'api_key' => $rawKey,
            'label' => 'Key Utama',
        ]);

    $response->assertCreated()
        ->assertJsonPath('key.secret_hint', 'AIza…XVwg')
        ->assertJsonPath('key.status', 'valid')
        ->assertJsonPath('counts.gemini', 1);

    expect($response->getContent())->not->toContain($rawKey)
        ->and($response->getContent())->not->toContain('secret_encrypted');

    $stored = UserApiKey::query()->where('user_id', $user->id)->firstOrFail();
    expect($stored->secret_encrypted)->not->toBe($rawKey)
        ->and($stored->decryptedSecret()['api_key'])->toBe($rawKey);
});

it('rejects an invalid Gemini key and does not save it', function () {
    Http::fake([
        'https://generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'API key not valid']], 400),
    ]);

    $user = User::factory()->create();

    $this->actingAs($user)
        ->postJson('/api/keys/gemini', [
            'api_key' => 'AIzaInvalidKey999999999999',
        ])
        ->assertStatus(422)
        ->assertJsonPath('code', 'KEY_INVALID');

    expect(UserApiKey::query()->where('user_id', $user->id)->count())->toBe(0);
});

it('rejects duplicate keys and enforces maximum 10 keys per provider', function () {
    Http::fake([
        'https://generativelanguage.googleapis.com/*' => Http::response(['models' => []], 200),
    ]);

    $user = User::factory()->create();

    $this->actingAs($user)
        ->postJson('/api/keys/gemini', ['api_key' => 'AIzaKeySlot01AAAAAAAAAAAAAA'])
        ->assertCreated();

    // Duplicate rejected
    $this->actingAs($user)
        ->postJson('/api/keys/gemini', ['api_key' => 'AIzaKeySlot01AAAAAAAAAAAAAA'])
        ->assertStatus(422)
        ->assertJsonPath('code', 'KEY_DUPLICATE');

    for ($i = 2; $i <= 10; $i++) {
        $this->actingAs($user)
            ->postJson('/api/keys/gemini', ['api_key' => "AIzaKeySlot{$i}BBBBBBBBBBBBBB"])
            ->assertCreated();
    }

    // 11th rejected
    $this->actingAs($user)
        ->postJson('/api/keys/gemini', ['api_key' => 'AIzaKeySlot11CCCCCCCCCCCCCC'])
        ->assertStatus(422)
        ->assertJsonPath('code', 'KEY_LIMIT_REACHED');

    expect(UserApiKey::query()->where('user_id', $user->id)->count())->toBe(10);
});

it('verifies and stores Cloudflare Workers AI credentials and prevents cross-user deletion', function () {
    Http::fake([
        'https://api.cloudflare.com/*' => Http::response(['result' => ['image' => 'base64']], 200),
    ]);

    $owner = User::factory()->create();
    $other = User::factory()->create();

    $res = $this->actingAs($owner)
        ->postJson('/api/keys/cloudflare', [
            'account_id' => 'cf-acct-123456',
            'api_token' => 'cf_tok_1234567890abcdef',
        ]);

    $res->assertCreated()
        ->assertJsonPath('key.secret_hint', 'cf_t…cdef')
        ->assertJsonPath('counts.cloudflare', 1);

    $keyId = (int) $res->json('key.id');

    $this->actingAs($other)
        ->deleteJson("/api/keys/cloudflare/{$keyId}")
        ->assertForbidden();

    $this->actingAs($owner)
        ->deleteJson("/api/keys/cloudflare/{$keyId}")
        ->assertOk()
        ->assertJsonPath('counts.cloudflare', 0);
});

it('rotates keys oldest-first and cools down keys on 429 quota errors', function () {
    Http::fake([
        'https://generativelanguage.googleapis.com/*' => Http::response(['models' => []], 200),
    ]);

    $user = User::factory()->create();
    /** @var ApiKeyService $apiKeyService */
    $apiKeyService = app(ApiKeyService::class);
    /** @var KeyPool $pool */
    $pool = app(KeyPool::class);

    $k1 = $apiKeyService->store($user, ApiKeyProvider::Gemini, ['api_key' => 'AIzaFirstKey0000000001']);
    $k2 = $apiKeyService->store($user, ApiKeyProvider::Gemini, ['api_key' => 'AIzaSecondKey000000002']);

    $calls = [];
    $result = $pool->runWithRotation($user, ApiKeyProvider::Gemini, function (UserApiKey $key) use (&$calls, $k1): string {
        $calls[] = $key->id;
        if ($key->id === $k1->id) {
            throw new ProviderKeyException('Kuota key habis', 'KEY_QUOTA', retryable: true);
        }

        return 'success-with-k2';
    });

    expect($result)->toBe('success-with-k2')
        ->and($calls)->toBe([$k1->id, $k2->id])
        ->and($k1->fresh()->status)->toBe(ApiKeyStatus::Cooldown)
        ->and($k2->fresh()->status)->toBe(ApiKeyStatus::Valid);

    // Expired cooldown recovers automatically
    $k1->forceFill(['cooldown_until' => now()->subMinute()])->save();
    $acquired = $pool->acquire($user, ApiKeyProvider::Gemini);
    expect($acquired?->id)->toBe($k1->id)
        ->and($k1->fresh()->status)->toBe(ApiKeyStatus::Valid);
});
