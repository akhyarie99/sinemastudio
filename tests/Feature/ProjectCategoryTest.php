<?php

declare(strict_types=1);

use App\Enums\AssetKind;
use App\Enums\AssetSource;
use App\Models\Project;
use App\Models\User;
use App\Models\UserDriveConnection;
use App\Services\Storage\GoogleDriveService;
use App\Services\Studio\AssetService;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

it('allows creating, updating, filtering, and clearing project categories and renders them on /projects', function () {
    $owner = User::factory()->create(['credit_balance' => 10]);
    $other = User::factory()->create(['credit_balance' => 10]);

    // 1. Create with category (trimmed) across studio types
    $createRes = $this->actingAs($owner)
        ->postJson('/api/projects', [
            'type' => 'podcast',
            'title' => 'Ngaji Malam Jumat',
            'category' => '  Islami  ',
            'duration_minutes' => 3,
        ])
        ->assertCreated();

    $uuid = (string) $createRes->json('project.uuid');
    expect($createRes->json('project.category'))->toBe('Islami');

    // Create second uncategorized project & third custom category project
    $this->actingAs($owner)
        ->postJson('/api/projects', [
            'type' => 'voice',
            'title' => 'VO Tanpa Kategori',
        ])
        ->assertCreated();

    $this->actingAs($owner)
        ->postJson('/api/projects', [
            'type' => 'ad',
            'title' => 'Iklan Herbal Klien A',
            'category' => 'Klien A Channel',
        ])
        ->assertCreated();

    // 2. Non-owner cannot update category
    $this->actingAs($other)
        ->patchJson("/api/projects/{$uuid}", ['category' => 'Horor'])
        ->assertForbidden();

    // 3. Owner updates category via PATCH and verifies index filter
    $this->actingAs($owner)
        ->patchJson("/api/projects/{$uuid}", ['category' => 'Edukasi'])
        ->assertOk()
        ->assertJsonPath('project.category', 'Edukasi');

    $filtered = $this->actingAs($owner)
        ->getJson('/api/projects?category=Edukasi')
        ->assertOk()
        ->json('projects');

    expect($filtered)->toHaveCount(1)
        ->and($filtered[0]['uuid'])->toBe($uuid);

    // 4. Inertia /projects props include category on rows + merged custom & default categories
    $this->actingAs($owner)
        ->get('/projects')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Projects')
            ->has('projects', 3)
            ->where('categories', fn ($cats) => collect($cats)->contains('Klien A Channel') && collect($cats)->contains('Edukasi') && collect($cats)->contains('Islami'))
        );

    // 5. Clearing category via empty string or null sets it to null
    $this->actingAs($owner)
        ->patchJson("/api/projects/{$uuid}", ['category' => '   '])
        ->assertOk()
        ->assertJsonPath('project.category', null);
});

it('organizes Google Drive backup into category subfolder when project has category', function () {
    config([
        'services.google.client_id' => 'test-client-id',
        'services.google.client_secret' => 'test-client-secret',
    ]);

    $owner = User::factory()->create(['credit_balance' => 10]);

    UserDriveConnection::query()->create([
        'user_id' => $owner->id,
        'drive_email' => 'creator@gmail.com',
        'refresh_token_encrypted' => Crypt::encryptString('fake-refresh-token-123'),
        'auto_backup' => true,
        'retention_days' => 60,
    ]);

    $project = Project::query()->create([
        'user_id' => $owner->id,
        'type' => 'voice',
        'title' => 'Kisah Sahabat Nabi',
        'category' => 'Islami',
        'language_code' => 'id',
        'duration_minutes' => 2.0,
    ]);

    $createdFolders = [];

    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'fake-access-token',
            'expires_in' => 3600,
        ], 200),
        'https://www.googleapis.com/drive/v3/files*' => function (HttpClientRequest $request) use (&$createdFolders) {
            if (strtoupper($request->method()) === 'POST') {
                $name = (string) ($request->data()['name'] ?? 'unknown');
                $parents = $request->data()['parents'] ?? [];
                $id = 'folder-'.count($createdFolders);
                $createdFolders[] = ['id' => $id, 'name' => $name, 'parents' => $parents];

                return Http::response(['id' => $id], 200);
            }

            return Http::response(['files' => []], 200);
        },
        'https://www.googleapis.com/upload/drive/v3/files*' => Http::response('', 200, [
            'Location' => 'https://upload.googleapis.com/resumable/session-cat',
        ]),
        'https://upload.googleapis.com/resumable/session-cat' => Http::response([
            'id' => 'drv-file-cat-1',
            'webViewLink' => 'https://drive.google.com/file/d/drv-file-cat-1/view',
        ], 200),
    ]);

    $fakeWavBytes = 'RIFF'.pack('V', 36 + 1000).'WAVEfmt '.str_repeat("\x01", 28).'data'.pack('V', 1000).str_repeat('A', 1000);

    $asset = app(AssetService::class)->storeBytes(
        user: $owner,
        bytes: $fakeWavBytes,
        kind: AssetKind::Audio,
        source: AssetSource::Tts,
        mime: 'audio/wav',
        extension: 'wav',
        project: $project,
        durationMs: 1000,
    );

    expect($asset->fresh()->drive_file_id)->toBe('drv-file-cat-1');

    // Verify folder hierarchy order: Root -> Category ('Islami') -> Project ('Kisah Sahabat Nabi')
    $names = array_column($createdFolders, 'name');
    expect($names)->toContain('Islami')
        ->and($names)->toContain('Kisah Sahabat Nabi');

    $islamiIdx = array_search('Islami', $names, true);
    $projectIdx = array_search('Kisah Sahabat Nabi', $names, true);
    expect($islamiIdx)->toBeInt()
        ->and($projectIdx)->toBeInt()
        ->and($createdFolders[$projectIdx]['parents'])->toContain($createdFolders[$islamiIdx]['id']);
});
