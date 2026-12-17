<?php

declare(strict_types=1);

use App\Enums\AssetKind;
use App\Enums\AssetSource;
use App\Models\Asset;
use App\Models\MusicAlbum;
use App\Models\MusicAlbumTrack;
use App\Models\MusicFile;
use App\Models\MusicGeneration;
use App\Models\MusicLoopJob;
use App\Models\Project;
use App\Models\Scene;
use App\Models\Shot;
use App\Models\User;
use App\Models\UserDriveConnection;
use App\Services\Storage\AssetFilenameResolver;
use App\Services\Studio\AssetService;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

it('resolves human-readable download and Google Drive filenames for album tracks, singles, VO, and loops', function () {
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
        'retention_days' => 7,
    ]);

    $uploadedDriveNames = [];
    $createdFolders = [];

    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'fake-access-token',
            'expires_in' => 3600,
        ], 200),
        'https://www.googleapis.com/drive/v3/files*' => function (HttpClientRequest $request) use (&$createdFolders) {
            if (strtoupper($request->method()) === 'POST') {
                $name = (string) ($request->data()['name'] ?? 'unknown');
                $id = 'drv-folder-'.count($createdFolders);
                $createdFolders[] = $name;

                return Http::response(['id' => $id], 200);
            }

            return Http::response(['files' => []], 200);
        },
        'https://www.googleapis.com/upload/drive/v3/files*' => function (HttpClientRequest $request) use (&$uploadedDriveNames) {
            $uploadedDriveNames[] = (string) ($request->data()['name'] ?? '');

            return Http::response('', 200, [
                'Location' => 'https://upload.googleapis.com/resumable/session-named',
            ]);
        },
        'https://upload.googleapis.com/resumable/session-named' => Http::response([
            'id' => 'drv-file-named-1',
            'webViewLink' => 'https://drive.google.com/file/d/drv-file-named-1/view',
        ], 200),
    ]);

    $album = MusicAlbum::query()->create([
        'user_id' => $owner->id,
        'title' => 'Spa Relaxation Oasis',
        'theme_idea' => 'Candlelit spa relaxation music',
        'genre' => 'Ambient Spa',
        'language_code' => 'en',
        'track_count' => 1,
        'aspect_ratio' => '16:9',
        'status' => 'ready',
    ]);

    $track = MusicAlbumTrack::query()->create([
        'music_album_id' => $album->id,
        'position' => 1,
        'title' => 'Whispering Desert Rain',
        'status' => 'music_ready',
    ]);

    $gen = MusicGeneration::query()->create([
        'user_id' => $owner->id,
        'album_track_id' => $track->id,
        'mode' => 'prompt',
        'title' => 'Whispering Desert Rain',
        'source' => 'album',
        'status' => 'completed',
        'progress' => 100,
    ]);

    $assetService = app(AssetService::class);
    $mp3Asset = $assetService->storeBytes(
        user: $owner,
        bytes: str_repeat('ID3', 100),
        kind: AssetKind::Audio,
        source: AssetSource::Mugen,
        mime: 'audio/mpeg',
        extension: 'mp3',
        durationMs: 180000,
        meta: [
            'music_generation_uuid' => $gen->uuid,
            'variant' => 1,
            'title' => $track->title,
        ],
    );

    MusicFile::query()->create([
        'music_generation_id' => $gen->id,
        'asset_id' => $assetService ? $mp3Asset->id : null,
        'variant' => 1,
        'mugen_file_id' => 'mugen-f-1',
    ]);

    // Check Content-Disposition filename when browser/audio player requests the signed URL
    $signedUrl = $assetService->signedUrl($mp3Asset);
    $downloadRes = $this->actingAs($owner)->get($signedUrl);
    $downloadRes->assertOk();
    expect((string) $downloadRes->headers->get('Content-Disposition'))
        ->toContain('01_Whispering_Desert_Rain_V1.mp3');

    // Check Google Drive received clean filename & Musik & Album folder
    expect($uploadedDriveNames)->toContain('01_Whispering_Desert_Rain_V1.mp3')
        ->and($createdFolders)->toContain('Musik & Album')
        ->and($createdFolders)->toContain('Spa Relaxation Oasis');

    // Also verify Single Song, Scene VO, Project VO, and 3h Loop resolution
    $resolver = app(AssetFilenameResolver::class);

    $singleGen = MusicGeneration::query()->create([
        'user_id' => $owner->id,
        'mode' => 'prompt',
        'title' => 'Candlelit Massage Calm',
        'source' => 'single',
        'status' => 'completed',
        'progress' => 100,
    ]);
    $singleAsset = $assetService->storeBytes(
        user: $owner,
        bytes: str_repeat('ID3', 50),
        kind: AssetKind::Audio,
        source: AssetSource::Mugen,
        mime: 'audio/mpeg',
        extension: 'mp3',
        meta: ['music_generation_uuid' => $singleGen->uuid, 'variant' => 2, 'title' => $singleGen->title],
    );
    MusicFile::query()->create([
        'music_generation_id' => $singleGen->id,
        'asset_id' => $singleAsset->id,
        'variant' => 2,
        'mugen_file_id' => 'mugen-f-single-2',
    ]);
    expect($resolver->resolveFilename($singleAsset))->toBe('Candlelit_Massage_Calm_V2.mp3');

    $project = Project::query()->create([
        'user_id' => $owner->id,
        'type' => 'voice',
        'title' => 'Kisah Malam Tenang',
        'language_code' => 'id',
        'duration_minutes' => 1.0,
    ]);
    $voAsset = $assetService->storeBytes(
        user: $owner,
        bytes: str_repeat('A', 200),
        kind: AssetKind::Audio,
        source: AssetSource::Tts,
        mime: 'audio/mpeg',
        extension: 'mp3',
        project: $project,
    );
    Scene::query()->create([
        'project_id' => $project->id,
        'position' => 1,
        'title' => 'Pembuka Senja',
        'narration' => 'Halo',
        'voice_asset_id' => $voAsset->id,
    ]);
    expect($resolver->resolveFilename($voAsset))->toBe('Kisah_Malam_Tenang_Adegan_01_Pembuka_Senja_VO.mp3');

    $shotImage = Asset::query()->create([
        'user_id' => $owner->id,
        'project_id' => $project->id,
        'kind' => AssetKind::Image,
        'disk' => 'local',
        'path' => 'studio/1/image/random-shot.png',
        'mime' => 'image/png',
        'size_bytes' => 512,
        'source' => AssetSource::Cloudflare,
    ]);
    $scene = Scene::query()->where('project_id', $project->id)->firstOrFail();
    Shot::query()->create([
        'scene_id' => $scene->id,
        'position' => 2,
        'title' => 'Lentera Malam',
        'image_prompt' => 'candlelight',
        'image_asset_id' => $shotImage->id,
    ]);
    expect($resolver->resolveFilename($shotImage))->toBe('Kisah_Malam_Tenang_Adegan_01_Shot_02_Lentera_Malam_Visual.png');

    $albumCompiled = Asset::query()->create([
        'user_id' => $owner->id,
        'kind' => AssetKind::Render,
        'disk' => 'local',
        'path' => 'studio/1/render/random-album-compiled.mp4',
        'mime' => 'video/mp4',
        'size_bytes' => 2048,
        'source' => AssetSource::External,
    ]);
    $album->forceFill(['compiled_asset_id' => $albumCompiled->id])->save();
    expect($resolver->resolveFilename($albumCompiled))->toBe('Spa_Relaxation_Oasis_Full_Album.mp4');

    $loopAsset = Asset::query()->create([
        'user_id' => $owner->id,
        'kind' => AssetKind::Render,
        'disk' => 'local',
        'path' => 'studio/1/render/random-loop.mp4',
        'mime' => 'video/mp4',
        'size_bytes' => 1024,
        'source' => AssetSource::External,
        'meta' => [
            'loop_title' => 'Spa Candlelit Ambience',
            'target_minutes' => 180,
        ],
    ]);
    expect($resolver->resolveFilename($loopAsset))->toBe('Spa_Candlelit_Ambience_Loop_3Jam.mp4');
});

it('renames legacy UUID-named files in Google Drive via drive:rename-assets artisan command', function () {
    config([
        'services.google.client_id' => 'test-client-id',
        'services.google.client_secret' => 'test-client-secret',
    ]);

    $owner = User::factory()->create(['credit_balance' => 10]);

    UserDriveConnection::query()->create([
        'user_id' => $owner->id,
        'drive_email' => 'creator@gmail.com',
        'refresh_token_encrypted' => Crypt::encryptString('fake-refresh-token-123'),
        'auto_backup' => false,
        'retention_days' => 7,
    ]);

    $patchedNames = [];

    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'fake-access-token',
            'expires_in' => 3600,
        ], 200),
        'https://www.googleapis.com/drive/v3/files/drv-legacy-1*' => function (HttpClientRequest $request) use (&$patchedNames) {
            if (strtoupper($request->method()) === 'PATCH') {
                $patchedNames[] = (string) ($request->data()['name'] ?? '');

                return Http::response(['id' => 'drv-legacy-1', 'name' => $request->data()['name'] ?? ''], 200);
            }

            return Http::response([
                'id' => 'drv-legacy-1',
                'name' => 'old-random-uuid-1234.mp4',
                'trashed' => false,
            ], 200);
        },
    ]);

    $loopAsset = Asset::query()->create([
        'user_id' => $owner->id,
        'kind' => AssetKind::Render,
        'disk' => 'local',
        'path' => 'studio/1/render/old-random-uuid-1234.mp4',
        'mime' => 'video/mp4',
        'size_bytes' => 1024,
        'source' => AssetSource::External,
        'drive_file_id' => 'drv-legacy-1',
        'drive_web_url' => 'https://drive.google.com/file/d/drv-legacy-1/view',
        'meta' => [
            'loop_title' => 'Spa Relaxation Music 3 Hours',
            'target_minutes' => 180,
        ],
    ]);

    $this->artisan('drive:rename-assets', ['--user' => $owner->id])
        ->assertSuccessful();

    expect($patchedNames)->toBe(['Spa_Relaxation_Music_3_Hours_Loop_3Jam.mp4']);
});
