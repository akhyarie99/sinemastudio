<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Models\Asset;
use App\Models\UserDriveConnection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

final class GoogleDriveService
{
    public const SCOPE_DRIVE_FILE = 'https://www.googleapis.com/auth/drive.file';

    public function __construct(
        private readonly AssetFilenameResolver $filenameResolver,
    ) {
    }

    public function ensureAccessToken(UserDriveConnection $conn): string
    {
        $cached = $conn->decryptedAccessToken();
        if ($cached !== null && $cached !== '' && $conn->token_expires_at !== null && $conn->token_expires_at->isAfter(now()->addMinutes(2))) {
            return $cached;
        }

        $refreshToken = $conn->decryptedRefreshToken();
        if ($refreshToken === '') {
            throw new RuntimeException('Refresh token Google Drive tidak tersedia. Silakan hubungkan ulang.');
        }

        GoogleOAuthSettingsService::applyConfig();

        $clientId = (string) config('services.google.client_id');
        $clientSecret = (string) config('services.google.client_secret');
        if ($clientId === '' || $clientSecret === '') {
            throw new RuntimeException('Kredensial Google OAuth server (GOOGLE_CLIENT_ID/SECRET) belum dikonfigurasi.');
        }

        $res = Http::asForm()
            ->timeout(20)
            ->post('https://oauth2.googleapis.com/token', [
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
                'refresh_token' => $refreshToken,
                'grant_type' => 'refresh_token',
            ]);

        if (! $res->successful()) {
            $err = (string) ($res->json('error_description') ?? $res->json('error') ?? 'Gagal memperbarui token Google Drive.');
            $conn->forceFill(['last_error' => $err])->save();
            throw new RuntimeException($err);
        }

        $token = trim((string) ($res->json('access_token') ?? ''));
        $expiresIn = max(60, (int) ($res->json('expires_in') ?? 3600));
        if ($token === '') {
            throw new RuntimeException('Access token Google Drive kosong.');
        }

        $conn->forceFill([
            'access_token_encrypted' => Crypt::encryptString($token),
            'token_expires_at' => now()->addSeconds($expiresIn),
            'last_error' => null,
        ])->save();

        return $token;
    }

    public function ensureFolder(string $accessToken, string $folderName, ?string $parentId = null): string
    {
        $safeName = str_replace("'", "\\'", trim($folderName) ?: 'Studio Produksi');
        $q = "mimeType='application/vnd.google-apps.folder' and name='{$safeName}' and trashed=false";
        if ($parentId !== null && $parentId !== '') {
            $q .= " and '{$parentId}' in parents";
        }

        $search = Http::withToken($accessToken)
            ->timeout(15)
            ->get('https://www.googleapis.com/drive/v3/files', [
                'q' => $q,
                'fields' => 'files(id,name)',
                'pageSize' => 1,
            ]);

        if ($search->successful()) {
            $existingId = $search->json('files.0.id');
            if (is_string($existingId) && $existingId !== '') {
                return $existingId;
            }
        }

        $metadata = [
            'name' => trim($folderName) ?: 'Sinema Studio',
            'mimeType' => 'application/vnd.google-apps.folder',
        ];
        if ($parentId !== null && $parentId !== '') {
            $metadata['parents'] = [$parentId];
        }

        $created = Http::withToken($accessToken)
            ->timeout(15)
            ->post('https://www.googleapis.com/drive/v3/files?fields=id', $metadata);

        if (! $created->successful()) {
            throw new RuntimeException('Gagal membuat folder di Google Drive: '.$created->body());
        }

        $newId = (string) ($created->json('id') ?? '');
        if ($newId === '') {
            throw new RuntimeException('ID folder Google Drive tidak dikembalikan.');
        }

        return $newId;
    }

    /**
     * Resolve an access token and ensure the Drive folder hierarchy exists for a project (and optional series).
     *
     * @return array{access_token: string, folder_id: string, folder_path: string}
     */
    public function ensureProjectFolderPath(
        UserDriveConnection $conn,
        ?string $projectTitle = null,
        ?string $seriesTitle = null,
        ?string $categoryName = null,
    ): array {
        $accessToken = $this->ensureAccessToken($conn);

        $rootName = (string) config('studio.storage.drive_root_folder', 'Studio Produksi Backup');
        $rootFolderId = $conn->folder_id;
        if (empty($rootFolderId)) {
            $rootFolderId = $this->ensureFolder($accessToken, $rootName);
            $conn->forceFill(['folder_id' => $rootFolderId])->save();
        }

        $pathParts = [$rootName];
        $targetFolderId = $rootFolderId;

        $catSub = Str::limit(trim((string) $categoryName), 60, '');
        if ($catSub !== '') {
            $targetFolderId = $this->ensureFolder($accessToken, $catSub, $targetFolderId);
            $pathParts[] = $catSub;
        }

        $seriesSub = Str::limit(trim((string) $seriesTitle), 80, '');
        if ($seriesSub !== '') {
            $targetFolderId = $this->ensureFolder($accessToken, $seriesSub, $targetFolderId);
            $pathParts[] = $seriesSub;
        }

        $subName = Str::limit(trim((string) $projectTitle), 80, '');
        if ($subName !== '') {
            $targetFolderId = $this->ensureFolder($accessToken, $subName, $targetFolderId);
            $pathParts[] = $subName;
        }

        return [
            'access_token' => $accessToken,
            'folder_id' => $targetFolderId,
            'folder_path' => implode(' / ', $pathParts),
        ];
    }

    /**
     * @return array{file_id: string, web_url: string}
     */
    public function uploadAsset(UserDriveConnection $conn, Asset $asset, ?string $projectTitle = null): array
    {
        $disk = Storage::disk($asset->disk);
        if (! $disk->exists($asset->path)) {
            throw new RuntimeException('Berkas lokal asset tidak ditemukan untuk diunggah ke Drive.');
        }

        $folderContext = $this->filenameResolver->resolveDriveFolderContext($asset);
        $folderProject = $folderContext['project'];
        if (($folderProject === null || $folderProject === '' || $folderProject === 'Umum') && $projectTitle !== null && trim($projectTitle) !== '') {
            $folderProject = $projectTitle;
        }

        $folderInfo = $this->ensureProjectFolderPath(
            $conn,
            $folderProject,
            $folderContext['series'],
            $folderContext['category'],
        );
        $accessToken = $folderInfo['access_token'];
        $targetFolderId = $folderInfo['folder_id'];

        $filename = $this->filenameResolver->resolveFilename($asset);
        $byteSize = (int) ($disk->size($asset->path) ?: $asset->size_bytes ?: 0);

        // Initiate resumable upload session so small WAVs and multi-GB MP4s both upload reliably.
        $init = Http::withToken($accessToken)
            ->withHeaders([
                'X-Upload-Content-Type' => $asset->mime ?: 'application/octet-stream',
                'X-Upload-Content-Length' => (string) $byteSize,
            ])
            ->timeout(20)
            ->post('https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable&fields=id,webViewLink', [
                'name' => $filename,
                'parents' => [$targetFolderId],
                'description' => "Studio Produksi Auto-Backup ({$asset->kind->value})",
            ]);

        if (! $init->successful()) {
            throw new RuntimeException('Gagal memulai sesi upload Google Drive: '.$init->body());
        }

        $uploadUrl = trim($init->header('Location'));
        if ($uploadUrl === '') {
            throw new RuntimeException('URL upload resumable Google Drive kosong.');
        }

        $mime = $asset->mime ?: 'application/octet-stream';
        if ($byteSize <= 10 * 1024 * 1024) {
            $bytes = (string) $disk->get($asset->path);
            $put = Http::withHeaders([
                'Content-Type' => $mime,
                'Content-Length' => (string) $byteSize,
            ])
                ->withBody($bytes, $mime)
                ->timeout(180)
                ->put($uploadUrl);

            if (! $put->successful()) {
                throw new RuntimeException('Gagal mengunggah berkas ke Google Drive: '.$put->body());
            }

            $fileId = (string) ($put->json('id') ?? '');
            $webUrl = (string) ($put->json('webViewLink') ?: "https://drive.google.com/file/d/{$fileId}/view");
        } else {
            // Stream in 8 MB chunks (multiples of 256 KB required by Drive resumable API).
            $stream = $disk->readStream($asset->path);
            if (! is_resource($stream)) {
                throw new RuntimeException('Gagal membuka stream berkas lokal untuk upload ke Drive.');
            }

            $chunkSize = 8 * 1024 * 1024;
            $offset = 0;
            $fileId = '';
            $webUrl = '';

            try {
                while (! feof($stream) && $offset < $byteSize) {
                    $chunk = '';
                    while (strlen($chunk) < $chunkSize && ! feof($stream)) {
                        $piece = fread($stream, $chunkSize - strlen($chunk));
                        if ($piece === false || $piece === '') {
                            break;
                        }
                        $chunk .= $piece;
                    }

                    $len = strlen($chunk);
                    if ($len === 0) {
                        break;
                    }

                    $end = $offset + $len - 1;
                    $res = Http::withHeaders([
                        'Content-Type' => $mime,
                        'Content-Length' => (string) $len,
                        'Content-Range' => "bytes {$offset}-{$end}/{$byteSize}",
                    ])
                        ->withBody($chunk, $mime)
                        ->timeout(300)
                        ->put($uploadUrl);

                    $status = $res->status();
                    if ($status === 308) {
                        $offset += $len;

                        continue;
                    }

                    if ($res->successful()) {
                        $fileId = (string) ($res->json('id') ?? '');
                        $webUrl = (string) ($res->json('webViewLink') ?: "https://drive.google.com/file/d/{$fileId}/view");
                        $offset += $len;

                        break;
                    }

                    throw new RuntimeException("Gagal mengunggah chunk Google Drive (HTTP {$status}): ".$res->body());
                }
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        }

        if ($fileId === '') {
            throw new RuntimeException('Google Drive tidak mengembalikan file ID.');
        }

        if ($webUrl === '') {
            $webUrl = "https://drive.google.com/file/d/{$fileId}/view";
        }

        return [
            'file_id' => $fileId,
            'web_url' => $webUrl,
        ];
    }

    public function verifyFileExists(UserDriveConnection $conn, string $fileId): bool
    {
        if (trim($fileId) === '') {
            return false;
        }

        try {
            $accessToken = $this->ensureAccessToken($conn);
            $res = Http::withToken($accessToken)
                ->timeout(15)
                ->get("https://www.googleapis.com/drive/v3/files/{$fileId}", [
                    'fields' => 'id,trashed',
                ]);

            if (! $res->successful()) {
                return false;
            }

            return ! (bool) ($res->json('trashed') ?? false);
        } catch (\Throwable) {
            return false;
        }
    }

    public function downloadFileBytes(UserDriveConnection $conn, string $fileId): string
    {
        $accessToken = $this->ensureAccessToken($conn);
        $res = Http::withToken($accessToken)
            ->timeout(180)
            ->get("https://www.googleapis.com/drive/v3/files/{$fileId}", [
                'alt' => 'media',
            ]);

        if (! $res->successful() || $res->body() === '') {
            throw new RuntimeException('Gagal menarik berkas arsip dari Google Drive.');
        }

        return $res->body();
    }

    /**
     * Stream a Google Drive file directly to a local filesystem path with ~2MB PHP RAM usage.
     */
    public function downloadFileToPath(UserDriveConnection $conn, string $fileId, string $destPath): int
    {
        $accessToken = $this->ensureAccessToken($conn);
        File::ensureDirectoryExists(dirname($destPath));

        $res = Http::withToken($accessToken)
            ->timeout(1800)
            ->withOptions(['sink' => $destPath])
            ->get("https://www.googleapis.com/drive/v3/files/{$fileId}", [
                'alt' => 'media',
            ]);

        if (! $res->successful()) {
            @unlink($destPath);
            throw new RuntimeException('Gagal menarik berkas arsip dari Google Drive.');
        }

        clearstatcache(true, $destPath);
        $size = is_file($destPath) ? (int) filesize($destPath) : 0;
        if ($size === 0) {
            $body = $res->body();
            if ($body !== '') {
                file_put_contents($destPath, $body);
                clearstatcache(true, $destPath);
                $size = is_file($destPath) ? (int) filesize($destPath) : 0;
            }
        }

        if ($size <= 0) {
            @unlink($destPath);
            throw new RuntimeException('Berkas hasil pulihan dari Google Drive kosong.');
        }

        return $size;
    }

    /**
     * Rename an existing Google Drive file only when its current Drive name differs from $newName.
     *
     * @return 'renamed'|'unchanged'|'missing'
     */
    public function renameFileIfNeeded(UserDriveConnection $conn, string $fileId, string $newName): string
    {
        if (trim($fileId) === '' || trim($newName) === '') {
            return 'missing';
        }

        $accessToken = $this->ensureAccessToken($conn);
        $metaRes = Http::withToken($accessToken)
            ->timeout(15)
            ->get("https://www.googleapis.com/drive/v3/files/{$fileId}", [
                'fields' => 'id,name,trashed',
            ]);

        if (! $metaRes->successful() || (bool) ($metaRes->json('trashed') ?? false)) {
            return 'missing';
        }

        $currentName = (string) ($metaRes->json('name') ?? '');
        if ($currentName === $newName) {
            return 'unchanged';
        }

        $patchRes = Http::withToken($accessToken)
            ->timeout(15)
            ->patch("https://www.googleapis.com/drive/v3/files/{$fileId}", [
                'name' => $newName,
            ]);

        if (! $patchRes->successful()) {
            throw new RuntimeException('Gagal mengubah nama file Google Drive: '.$patchRes->body());
        }

        return 'renamed';
    }
}
