<?php

declare(strict_types=1);

use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('menambahkan security headers pada setiap respons HTTP', function () {
    $response = $this->get('/');

    $response->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()')
        ->assertHeader('Content-Security-Policy');
});

it('menampilkan halaman legal terms dan privacy', function () {
    $this->get('/legal/terms')
        ->assertOk()
        ->assertInertia(
            fn ($page) => $page
            ->component('Legal/Page')
            ->where('kind', 'terms')
        );

    $this->get('/legal/privacy')
        ->assertOk()
        ->assertInertia(
            fn ($page) => $page
            ->component('Legal/Page')
            ->where('kind', 'privacy')
        );
});

it('mengizinkan ekspor data akun dan penghapusan serta anonimisasi akun', function () {
    $user = User::factory()->create([
        'name' => 'Budi Santoso',
        'email' => 'budi@example.test',
        'google_id' => 'google-budi-123',
        'credit_balance' => 15,
    ]);
    $project = Project::query()->create([
        'user_id' => $user->id,
        'type' => 'motion',
        'title' => 'Proyek Privasi',
    ]);

    $this->actingAs($user)
        ->getJson('/api/account/export')
        ->assertOk()
        ->assertJsonPath('user.email', 'budi@example.test')
        ->assertJsonPath('user.credit_balance', 15)
        ->assertJsonPath('projects.0.uuid', $project->uuid);

    $this->actingAs($user)
        ->deleteJson('/api/account')
        ->assertOk()
        ->assertJsonStructure(['message']);

    $fresh = $user->fresh();
    expect($fresh)->not->toBeNull()
        ->and($fresh->name)->toBe('Pengguna Terhapus')
        ->and($fresh->email)->toContain('@deleted.local')
        ->and($fresh->google_id)->toBeNull()
        ->and($fresh->is_banned)->toBeTrue()
        ->and($project->fresh()?->deleted_at)->not->toBeNull();
});
