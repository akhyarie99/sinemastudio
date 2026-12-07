<?php

declare(strict_types=1);

use App\Enums\CreditReason;
use App\Models\CreditLedger;
use App\Models\GenerationJob;
use App\Models\Project;
use App\Models\Scene;
use App\Models\Shot;
use App\Models\User;
use App\Services\Credits\CreditService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Http;
use Laravel\Pennant\Feature;

it('rejects Pro image with 0 credits without calling provider', function () {
    $this->seed(DatabaseSeeder::class);
    config(['services.kie.api_key' => 'kie-test-key']);
    Http::fake();

    $user = User::factory()->create(['credit_balance' => 0]);
    $project = Project::query()->create(['user_id' => $user->id, 'type' => 'video', 'title' => 'Uji Pro']);
    $scene = Scene::query()->create(['project_id' => $project->id, 'position' => 1, 'title' => 'S1', 'narration' => 'Halo']);
    $shot = Shot::query()->create(['scene_id' => $scene->id, 'position' => 1, 'title' => 'Sh1', 'image_prompt' => 'Gunung']);

    $this->actingAs($user)
        ->postJson("/api/shots/{$shot->id}/image", ['route' => 'pro'])
        ->assertStatus(402)
        ->assertJsonPath('code', 'INSUFFICIENT_CREDITS');
    Http::assertNothingSent();
});

it('prevents double charge when Pro image is clicked twice rapidly', function () {
    \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2026-12-07 10:00:10'));
    $this->seed(DatabaseSeeder::class);
    config(['services.kie.api_key' => 'kie-test-key']);

    $img = imagecreatetruecolor(64, 64);
    ob_start();
    imagepng($img);
    imagedestroy($img);
    $pngBytes = (string) ob_get_clean();

    Http::fake([
        'https://api.kie.ai/*' => Http::response(['data' => ['image_base64' => base64_encode($pngBytes)]], 200),
    ]);

    $user = User::factory()->create(['credit_balance' => 0]);
    app(CreditService::class)->adjust($user, 5, CreditReason::Topup);
    $project = Project::query()->create(['user_id' => $user->id, 'type' => 'video', 'title' => 'Uji Pro Idemp']);
    $scene = Scene::query()->create(['project_id' => $project->id, 'position' => 1, 'title' => 'S1', 'narration' => 'Halo']);
    $shot = Shot::query()->create(['scene_id' => $scene->id, 'position' => 1, 'title' => 'Sh1', 'image_prompt' => 'Gunung']);

    $r1 = $this->actingAs($user)->postJson("/api/shots/{$shot->id}/image", ['route' => 'pro'])->assertStatus(202);
    $r2 = $this->actingAs($user)->postJson("/api/shots/{$shot->id}/image", ['route' => 'pro'])->assertStatus(202);

    expect($r1->json('job.uuid'))->toBe($r2->json('job.uuid'))
        ->and($user->fresh()->credit_balance)->toBe(4)
        ->and(GenerationJob::query()->where('user_id', $user->id)->count())->toBe(1);
    \Illuminate\Support\Carbon::setTestNow();
});

it('refunds credits automatically when Image-to-Video fails', function () {
    $this->seed(DatabaseSeeder::class);
    config(['services.kie.api_key' => 'kie-test-key']);

    Http::fake([
        'https://api.kie.ai/*' => Http::response(['error' => 'upstream fail'], 500),
    ]);

    $user = User::factory()->create(['credit_balance' => 0]);
    app(CreditService::class)->adjust($user, 20, CreditReason::Topup);
    $project = Project::query()->create(['user_id' => $user->id, 'type' => 'video', 'title' => 'Uji Video']);
    $scene = Scene::query()->create(['project_id' => $project->id, 'position' => 1, 'title' => 'S1', 'narration' => 'Halo']);
    $shot = Shot::query()->create(['scene_id' => $scene->id, 'position' => 1, 'title' => 'Sh1', 'image_prompt' => 'Ombak laut']);

    $res = $this->actingAs($user)
        ->postJson("/api/shots/{$shot->id}/video", ['model_slug' => 'bytedance-v1-pro-fast'])
        ->assertStatus(202);

    $jobUuid = (string) $res->json('job.uuid');

    $this->actingAs($user)->getJson("/api/jobs/{$jobUuid}")
        ->assertOk()
        ->assertJsonPath('status', 'refunded');

    expect($user->fresh()->credit_balance)->toBe(20)
        ->and(CreditLedger::query()->where('user_id', $user->id)->where('reason', CreditReason::Refund)->exists())->toBeTrue();
});

it('monitors Kie.ai provider balance and disables pro-generation when below threshold', function () {
    config(['services.kie.api_key' => 'kie-test-key']);
    Http::fake([
        'https://api.kie.ai/v1/account/credits' => Http::response(['data' => ['balance' => 12]], 200),
    ]);

    $this->artisan('provider:balance')->assertExitCode(0);
    expect(Feature::active('pro-generation'))->toBeFalse();
});

it('exports, duplicates, and imports project JSON while stripping foreign properties', function () {
    $this->seed(DatabaseSeeder::class);
    $user = User::factory()->create();
    $project = Project::query()->create(['user_id' => $user->id, 'type' => 'video', 'title' => 'Asli']);
    $scene = Scene::query()->create(['project_id' => $project->id, 'position' => 1, 'title' => 'S1', 'narration' => 'Narasi']);
    Shot::query()->create(['scene_id' => $scene->id, 'position' => 1, 'title' => 'Sh1', 'image_prompt' => 'Prompt']);

    $this->actingAs($user)->postJson("/api/projects/{$project->uuid}/duplicate")->assertCreated();
    expect(Project::query()->where('user_id', $user->id)->count())->toBe(2);

    $exported = $this->actingAs($user)->getJson("/api/projects/{$project->uuid}/export")->assertOk()->json();
    $exported['project']['is_admin'] = true;
    $exported['project']['credit_balance'] = 999999;
    $exported['foreign_root'] = 'malicious';

    $imported = $this->actingAs($user)->postJson('/api/projects/import', ['data' => $exported])->assertCreated();
    expect($imported->json('project.title'))->toBe('Asli')
        ->and(Project::query()->where('user_id', $user->id)->count())->toBe(3);
});

it('enforces admin role on admin panel and allows credit adjustment and ban control', function () {
    $this->seed(DatabaseSeeder::class);
    $regular = User::factory()->create();
    $admin = User::factory()->admin()->create();
    $target = User::factory()->create(['credit_balance' => 0]);

    $this->actingAs($regular)->get('/admin')->assertForbidden();
    $this->actingAs($admin)->get('/admin')->assertOk();

    $this->actingAs($admin)
        ->postJson("/admin/users/{$target->id}/credits", ['delta' => 50, 'note' => 'Bonus admin'])
        ->assertOk()
        ->assertJsonPath('credit_balance', 50);

    $this->actingAs($admin)
        ->postJson("/admin/users/{$target->id}/ban", ['is_banned' => true, 'banned_reason' => 'Spam'])
        ->assertOk();

    expect($target->fresh()->is_banned)->toBeTrue();
});

it('allows admin to edit user profile, adjust balance, delete user safely, and test email/wa gateways', function () {
    $this->seed(DatabaseSeeder::class);
    \Illuminate\Support\Facades\Mail::fake();
    config([
        'services.wa_responder.base_url' => 'https://crm.waresponder.com/api/v1',
        'services.wa_responder.token' => 'test-wa-token',
    ]);
    Http::fake([
        'https://crm.waresponder.com/api/v1/*' => Http::response(['success' => true], 200),
    ]);

    $admin = User::factory()->admin()->create();
    $target = User::factory()->create(['credit_balance' => 10, 'email' => 'lama@contoh.test']);
    Project::query()->create(['user_id' => $target->id, 'type' => 'motion', 'title' => 'P Target']);

    // Edit user + normalize phone + update balance with ledger consistency
    $this->actingAs($admin)
        ->putJson("/admin/users/{$target->id}", [
            'name' => 'Nama Baru',
            'email' => 'baru@contoh.test',
            'phone_wa' => '085612345678',
            'role' => 'user',
            'credit_balance' => 35,
        ])
        ->assertOk()
        ->assertJsonPath('user.name', 'Nama Baru')
        ->assertJsonPath('user.phone_wa', '6285612345678')
        ->assertJsonPath('user.credit_balance', 35);

    expect(CreditLedger::query()->where('user_id', $target->id)->sum('delta'))->toBe(25);

    // Self-delete is blocked
    $this->actingAs($admin)
        ->deleteJson("/admin/users/{$admin->id}")
        ->assertStatus(422);

    // Delete target user cleanly
    $this->actingAs($admin)
        ->deleteJson("/admin/users/{$target->id}")
        ->assertOk();
    expect(User::query()->find($target->id))->toBeNull();

    // Test Resend & WA Responder admin diagnostics
    $this->actingAs($admin)
        ->postJson('/admin/gateway/test-email', ['email' => 'uji@gmail.com'])
        ->assertOk();
    \Illuminate\Support\Facades\Mail::assertSentCount(1);

    $this->actingAs($admin)
        ->postJson('/admin/gateway/test-wa', ['phone' => '08123456789'])
        ->assertOk();
});
