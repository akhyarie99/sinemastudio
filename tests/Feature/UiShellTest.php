<?php

declare(strict_types=1);

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Inertia\Testing\AssertableInertia as Assert;

it('renders dashboard shell with auth balance, key counts, announcement, and site settings', function () {
    $this->seed(DatabaseSeeder::class);

    $user = User::factory()->create([
        'credit_balance' => 4,
        'locale' => 'id',
    ]);

    $this->actingAs($user)
        ->get('/dashboard')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard')
            ->where('auth.user.credit_balance', 4)
            ->where('auth.user.key_counts.gemini', 0)
            ->where('auth.user.key_counts.cloudflare', 0)
            ->where('auth.user.key_counts.max', 10)
            ->where('latest_announcement.version', 1)
            ->has('site.support_whatsapp_url.url'));
});

it('serves cached catalog and saves user announcement dismissal and locale preferences', function () {
    $this->seed(DatabaseSeeder::class);
    $user = User::factory()->create(['locale' => 'id']);

    $this->actingAs($user)
        ->getJson('/api/catalog')
        ->assertOk()
        ->assertJsonCount(16, 'niches')
        ->assertJsonCount(11, 'motion_styles')
        ->assertJsonCount(20, 'visual_styles')
        ->assertJsonCount(48, 'voices')
        ->assertJsonCount(4, 'credit_packages')
        ->assertJsonCount(14, 'faqs');

    $this->actingAs($user)
        ->postJson('/api/preferences/dismiss-announcement', ['version' => 1])
        ->assertOk()
        ->assertJsonPath('dismissed_announcement_version', 1);

    $this->actingAs($user)
        ->patchJson('/api/preferences/locale', ['locale' => 'en'])
        ->assertOk()
        ->assertJsonPath('locale', 'en');

    expect($user->fresh()->locale)->toBe('en')
        ->and($user->preferences()->firstOrFail()->dismissed_announcement_version)->toBe(1);
});
