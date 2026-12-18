<?php

declare(strict_types=1);

use App\Enums\AssetKind;
use App\Enums\AssetSource;
use App\Models\Project;
use App\Models\User;
use App\Models\UserDriveConnection;
use App\Services\Studio\AssetService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

it('backs up assets to Google Drive, purges expired VPS files safely, redirects download, and restores on demand', function () {
    config([
        'services.google.client_id' => 'test-client-id',
        'services.google.client_secret' => 'test-client-secret',
    ]);

    $owner = User::factory()->create(['credit_balance' => 10]);
    $otherUser = User::factory()->create(['credit_balance' => 10]);

    $conn = UserDriveConnection::query()->create([
        'user_id' => $owner->id,
        'drive_email' => 'creator@gmail.com',
        'refresh_token_encrypted' => Crypt::encryptString('fake-refresh-token-123'),
        'auto_backup' => true,
        'retention_days' => 60,
    ]);

    $project = Project::query()->create([
        'user_id' => $owner->id,
        'type' => 'voice',
        'title' => 'Cerita Lama Arsip',
        'language_code' => 'id',
        'duration_minutes' => 2.0,
    ]);

    $fakeWavBytes = 'RIFF'.pack('V', 36 + 2000).'WAVEfmt '.str_repeat("\x01", 28).'data'.pack('V', 2000).str_repeat('A', 2000);

    // 1. Create an old asset (70 days old > 60-day retention) and a fresh asset (5 days old)
    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'fake-access-token',
            'expires_in' => 3600,
        ], 200),
        'https://www.googleapis.com/drive/v3/files?*' => Http::response([
            'files' => [['id' => 'drv-folder-1', 'name' => 'Studio Produksi Backup']],
        ], 200),
        'https://www.googleapis.com/drive/v3/files/*' => function ($request) {
            if (($request['alt'] ?? null) === 'media') {
                return Http::response('RESTORED_AUDIO_PAYLOAD', 200);
            }

            return Http::response(['id' => 'drv-file-old', 'trashed' => false], 200);
        },
        'https://www.googleapis.com/drive/v3/files' => Http::response(['id' => 'drv-folder-sub'], 200),
        'https://www.googleapis.com/upload/drive/v3/files*' => Http::response('', 200, [
            'Location' => 'https://upload.googleapis.com/resumable/session-1',
        ]),
        'https://upload.googleapis.com/resumable/session-1' => Http::response([
            'id' => 'drv-file-old',
            'webViewLink' => 'https://drive.google.com/file/d/drv-file-old/view',
        ], 200),
    ]);

    $assetService = app(AssetService::class);
    $oldAsset = $assetService->storeBytes(
        user: $owner,
        bytes: $fakeWavBytes,
        kind: AssetKind::Audio,
        source: AssetSource::Tts,
        mime: 'audio/wav',
        extension: 'wav',
        project: $project,
        durationMs: 2000,
    );
    $oldAsset->forceFill(['created_at' => now()->subDays(70)])->save();

    $recentAsset = $assetService->storeBytes(
        user: $owner,
        bytes: $fakeWavBytes,
        kind: AssetKind::Audio,
        source: AssetSource::Tts,
        mime: 'audio/wav',
        extension: 'wav',
        project: $project,
        durationMs: 2000,
    );

    // Since auto_backup queued BackupAssetToDriveJob synchronously in test env, both assets should already be backed up!
    expect($oldAsset->fresh()->drive_file_id)->toBe('drv-file-old')
        ->and($oldAsset->fresh()->drive_web_url)->toBe('https://drive.google.com/file/d/drv-file-old/view')
        ->and($recentAsset->fresh()->drive_file_id)->toBe('drv-file-old');

    // Update retention setting to 60 days cleanly
    $this->actingAs($owner)
        ->patchJson('/api/drive/settings', ['retention_days' => 60, 'auto_backup' => true])
        ->assertOk()
        ->assertJsonPath('drive_connection.retention_days', 60);

    // Purge expired local files (oldAsset is 70d > 60d -> purged; recentAsset is 0d -> kept on VPS!)
    $purgeRes = $this->actingAs($owner)
        ->postJson('/api/drive/purge-now')
        ->assertOk();

    expect($purgeRes->json('result.purged'))->toBe(1)
        ->and($oldAsset->fresh()->isArchivedToDrive())->toBeTrue()
        ->and(Storage::disk($oldAsset->disk)->exists($oldAsset->path))->toBeFalse()
        ->and($recentAsset->fresh()->isArchivedToDrive())->toBeFalse()
        ->and(Storage::disk($recentAsset->disk)->exists($recentAsset->path))->toBeTrue()
        ->and($owner->fresh()->storage_used_bytes)->toBe($recentAsset->size_bytes);

    // Signed download URL on archived asset redirects straight to Google Drive!
    $signed = $assetService->signedUrl($oldAsset->fresh());
    $this->actingAs($owner)
        ->get($signed)
        ->assertRedirect('https://drive.google.com/file/d/drv-file-old/view');

    // Cross-user cannot restore owner's archived asset
    $this->actingAs($otherUser)
        ->postJson("/api/assets/{$oldAsset->uuid}/restore-drive")
        ->assertForbidden();

    // Owner restores archived asset back to VPS
    $this->actingAs($owner)
        ->postJson("/api/assets/{$oldAsset->uuid}/restore-drive")
        ->assertOk();

    expect($oldAsset->fresh()->isArchivedToDrive())->toBeFalse()
        ->and(Storage::disk($oldAsset->disk)->exists($oldAsset->path))->toBeTrue()
        ->and(Storage::disk($oldAsset->disk)->get($oldAsset->path))->toBe('RESTORED_AUDIO_PAYLOAD');

    // Also confirm /projects Inertia page exposes Drive status cleanly & Admin gets 50GB effective storage limit
    $admin = User::factory()->create(['role' => \App\Enums\UserRole::Admin]);
    $this->actingAs($admin)
        ->get('/projects')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('storage_limit_bytes', 50 * 1024 * 1024 * 1024));

    $this->actingAs($owner)
        ->get('/projects')
        ->assertOk();

    // Direct-to-Drive upload-session endpoint returns scoped folder hierarchy & token only to owner
    $sessionRes = $this->actingAs($owner)
        ->getJson('/api/drive/upload-session?folder_name=Part+1&series_title=Seri+Misteri')
        ->assertOk();
    expect($sessionRes->json('connected'))->toBeTrue()
        ->and($sessionRes->json('access_token'))->toBe('fake-access-token')
        ->and($sessionRes->json('folder_path'))->toBe('Studio Produksi Backup / Seri Misteri / Part 1');

    // Unconnected user cannot mint another user's Drive session
    $this->actingAs($otherUser)
        ->getJson('/api/drive/upload-session')
        ->assertStatus(422);

    // Quick retention 0 days (immediately purge after verified backup) frees remaining VPS bytes cleanly
    $this->actingAs($owner)
        ->patchJson('/api/drive/settings', ['retention_days' => 0, 'auto_backup' => true])
        ->assertOk()
        ->assertJsonPath('drive_connection.retention_days', 0);

    $purgeZero = $this->actingAs($owner)
        ->postJson('/api/drive/purge-now')
        ->assertOk();
    expect($purgeZero->json('result.purged'))->toBeGreaterThanOrEqual(1)
        ->and($owner->fresh()->storage_used_bytes)->toBe(0);

    // Verify 7-day retention blocks normal purge for fresh asset, while force=true frees VPS immediately
    $this->actingAs($owner)
        ->patchJson('/api/drive/settings', ['retention_days' => 7, 'auto_backup' => true])
        ->assertOk();
    $freshAsset = $assetService->storeBytes(
        user: $owner,
        bytes: $fakeWavBytes,
        kind: AssetKind::Audio,
        source: AssetSource::Tts,
        mime: 'audio/wav',
        extension: 'wav',
        project: $project,
        durationMs: 2000,
    );
    expect($this->actingAs($owner)->postJson('/api/drive/purge-now')->assertOk()->json('result.purged'))->toBe(0);

    $forceRes = $this->actingAs($owner)
        ->postJson('/api/drive/purge-now', ['force' => true])
        ->assertOk();
    expect($forceRes->json('result.purged'))->toBe(1)
        ->and($forceRes->json('storage_used_bytes'))->toBe(0)
        ->and($freshAsset->fresh()->isArchivedToDrive())->toBeTrue();
});

it('lets admin configure Google OAuth credentials via Admin Panel without editing .env and blocks non-admin', function () {
    config([
        'services.google.client_id' => null,
        'services.google.client_secret' => null,
    ]);

    $admin = User::factory()->create(['role' => \App\Enums\UserRole::Admin]);
    $regular = User::factory()->create(['role' => \App\Enums\UserRole::User]);

    $this->actingAs($regular)
        ->postJson('/admin/gateway/google-oauth', [
            'client_id' => 'test-oauth-client-id.apps.googleusercontent.com',
            'client_secret' => 'GOCSPX-secret-123456',
        ])
        ->assertForbidden();

    $saveRes = $this->actingAs($admin)
        ->postJson('/admin/gateway/google-oauth', [
            'client_id' => 'test-oauth-client-id.apps.googleusercontent.com',
            'client_secret' => 'GOCSPX-secret-123456',
            'redirect_uri' => 'http://127.0.0.1:8010/auth/google/callback',
            'drive_redirect_uri' => 'http://127.0.0.1:8010/auth/google-drive/callback',
        ])
        ->assertOk();

    expect($saveRes->json('google_oauth.configured'))->toBeTrue()
        ->and($saveRes->json('google_oauth.source'))->toBe('admin_panel')
        ->and($saveRes->json('google_oauth.has_secret'))->toBeTrue()
        ->and($saveRes->json('google_oauth.client_secret_hint'))->not->toContain('secret-123456')
        ->and(config('services.google.client_id'))->toBe('test-oauth-client-id.apps.googleusercontent.com')
        ->and(config('services.google.drive_redirect'))->toBe('http://127.0.0.1:8010/auth/google-drive/callback');

    // Stored in SiteSetting encrypted
    $raw = \App\Models\SiteSetting::getValue('google_oauth');
    expect($raw['client_secret_encrypted'] ?? '')->not->toBeEmpty()
        ->and($raw['client_secret_encrypted'] ?? '')->not->toBe('GOCSPX-secret-123456');

    $this->actingAs($admin)->get('/admin')->assertOk();
});
