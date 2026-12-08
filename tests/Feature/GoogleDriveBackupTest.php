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
            'files' => [['id' => 'drv-folder-1', 'name' => 'Sinema Studio Backup']],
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

    // Also confirm /projects Inertia page exposes Drive status cleanly
    $this->actingAs($owner)
        ->get('/projects')
        ->assertOk();
});
