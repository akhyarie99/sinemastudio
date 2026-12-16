<?php

declare(strict_types=1);

namespace App\Services\Studio;

use App\Enums\AssetKind;
use App\Enums\AssetSource;
use App\Jobs\BackupAssetToDriveJob;
use App\Models\Asset;
use App\Models\Project;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Intervention\Image\ImageManager;
use InvalidArgumentException;

final class AssetService
{
    /**
     * @var array<AssetKind::value-of|string, list<string>>
     */
    private const ALLOWED_MIMES = [
        'image' => ['image/jpeg', 'image/png', 'image/webp'],
        'ref' => ['image/jpeg', 'image/png', 'image/webp'],
        'logo' => ['image/png', 'image/webp'],
        'audio' => ['audio/mpeg', 'audio/mp3', 'audio/wav', 'audio/x-wav', 'audio/mp4', 'audio/x-m4a', 'audio/ogg'],
        'bgm' => ['audio/mpeg', 'audio/mp3', 'audio/wav', 'audio/x-wav', 'audio/ogg'],
        'video' => ['video/mp4', 'video/webm', 'video/quicktime'],
    ];

    private const DANGEROUS_EXTENSIONS = ['php', 'phtml', 'phar', 'js', 'html', 'htm', 'exe', 'sh', 'bat', 'cmd', 'svg'];

    public function storeUploadedFile(
        User $user,
        UploadedFile $file,
        AssetKind $kind,
        ?Project $project = null,
        ?int $durationMs = null,
    ): Asset {
        $this->assertSafeFilename($file->getClientOriginalName());

        $mime = (string) ($file->getMimeType() ?: $file->getClientMimeType());
        $allowed = self::ALLOWED_MIMES[$kind->value] ?? [];
        if (! in_array($mime, $allowed, true)) {
            throw new InvalidArgumentException("Tipe berkas ({$mime}) tidak diizinkan untuk {$kind->value}.");
        }

        $maxBytes = (int) config("studio.storage.max_upload_bytes.{$kind->value}", 10 * 1024 * 1024);
        $size = (int) ($file->getSize() ?: 0);
        if ($size <= 0 || $size > $maxBytes) {
            throw new InvalidArgumentException('Ukuran berkas melebihi batas maksimum yang diizinkan.');
        }

        $rawBytes = (string) file_get_contents($file->getRealPath());
        $width = null;
        $height = null;
        $extension = strtolower($file->getClientOriginalExtension() ?: $this->extensionFromMime($mime));

        if (in_array($kind, [AssetKind::Image, AssetKind::Ref, AssetKind::Logo], true)) {
            // Re-encode with Intervention Image to strip all EXIF/metadata and normalize dimensions.
            $image = ImageManager::gd()->read($rawBytes);
            $width = $image->width();
            $height = $image->height();

            if ($mime === 'image/png') {
                $rawBytes = (string) $image->toPng();
                $extension = 'png';
            } elseif ($mime === 'image/webp') {
                $rawBytes = (string) $image->toWebp(90);
                $extension = 'webp';
            } else {
                $rawBytes = (string) $image->toJpeg(90);
                $extension = 'jpg';
            }
        }

        return $this->storeBytes(
            user: $user,
            bytes: $rawBytes,
            kind: $kind,
            source: AssetSource::Upload,
            mime: $mime,
            extension: $extension,
            project: $project,
            width: $width,
            height: $height,
            durationMs: $durationMs,
        );
    }

    private function effectiveMaxStorageBytes(User $user): int
    {
        $maxStorage = (int) config('studio.storage.max_bytes_per_user', 2 * 1024 * 1024 * 1024);
        if ($user->isAdmin()) {
            return max($maxStorage, 50 * 1024 * 1024 * 1024);
        }

        return $maxStorage;
    }

    /**
     * @param  array<string, mixed>|null  $meta
     */
    public function storeBytes(
        User $user,
        string $bytes,
        AssetKind $kind,
        AssetSource $source,
        string $mime,
        string $extension,
        ?Project $project = null,
        ?int $width = null,
        ?int $height = null,
        ?int $durationMs = null,
        ?array $meta = null,
        bool $bypassQuota = false,
    ): Asset {
        $sizeBytes = strlen($bytes);
        $maxStorage = $this->effectiveMaxStorageBytes($user);

        $asset = DB::transaction(function () use ($user, $bytes, $sizeBytes, $maxStorage, $kind, $source, $mime, $extension, $project, $width, $height, $durationMs, $meta, $bypassQuota): Asset {
            /** @var User $lockedUser */
            $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if (! $bypassQuota && ($lockedUser->storage_used_bytes + $sizeBytes) > $maxStorage) {
                $gb = max(1, (int) round($maxStorage / (1024 * 1024 * 1024)));
                throw new InvalidArgumentException("Kapasitas penyimpanan akun Anda ({$gb} GB) sudah penuh. Hubungkan Google Drive untuk auto-arsip.");
            }

            $disk = (string) config('filesystems.default', 'local');
            $uuid = (string) Str::uuid();
            $safeExt = preg_replace('/[^a-z0-9]/i', '', $extension) ?: 'bin';
            $path = sprintf('studio/%d/%s/%s.%s', $lockedUser->id, $kind->value, $uuid, $safeExt);

            Storage::disk($disk)->put($path, $bytes);

            $asset = Asset::query()->create([
                'uuid' => $uuid,
                'user_id' => $lockedUser->id,
                'project_id' => $project?->id,
                'kind' => $kind,
                'disk' => $disk,
                'path' => $path,
                'mime' => $mime,
                'size_bytes' => $sizeBytes,
                'width' => $width,
                'height' => $height,
                'duration_ms' => $durationMs,
                'source' => $source,
                'meta' => $meta,
            ]);

            $lockedUser->storage_used_bytes += $sizeBytes;
            $lockedUser->save();

            return $asset;
        });

        if (
            in_array($kind, [AssetKind::Render, AssetKind::Audio, AssetKind::Video], true)
            && $user->driveConnection()->where('auto_backup', true)->exists()
        ) {
            BackupAssetToDriveJob::dispatch($asset->id)->afterCommit();
        }

        return $asset;
    }

    /**
     * Stream-store a large local file (e.g. 5-10h loop MP4) without loading it into memory.
     *
     * @param  array<string, mixed>|null  $meta
     */
    public function storeLocalFile(
        User $user,
        string $localFilePath,
        AssetKind $kind,
        AssetSource $source,
        string $mime,
        string $extension,
        ?Project $project = null,
        ?int $width = null,
        ?int $height = null,
        ?int $durationMs = null,
        ?array $meta = null,
        bool $bypassQuota = false,
        bool $skipAutoBackup = false,
    ): Asset {
        if (! is_file($localFilePath)) {
            throw new InvalidArgumentException('Berkas output lokal tidak ditemukan.');
        }

        $sizeBytes = (int) (filesize($localFilePath) ?: 0);
        $maxStorage = $this->effectiveMaxStorageBytes($user);

        $asset = DB::transaction(function () use (
            $user,
            $localFilePath,
            $sizeBytes,
            $maxStorage,
            $kind,
            $source,
            $mime,
            $extension,
            $project,
            $width,
            $height,
            $durationMs,
            $meta,
            $bypassQuota,
        ): Asset {
            /** @var User $lockedUser */
            $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if (! $bypassQuota && ($lockedUser->storage_used_bytes + $sizeBytes) > $maxStorage) {
                $gb = max(1, (int) round($maxStorage / (1024 * 1024 * 1024)));
                throw new InvalidArgumentException("Kapasitas penyimpanan akun Anda ({$gb} GB) sudah penuh. Hubungkan Google Drive untuk auto-arsip.");
            }

            $disk = (string) config('filesystems.default', 'local');
            $uuid = (string) Str::uuid();
            $safeExt = preg_replace('/[^a-z0-9]/i', '', $extension) ?: 'mp4';
            $path = sprintf('studio/%d/%s/%s.%s', $lockedUser->id, $kind->value, $uuid, $safeExt);

            $stream = fopen($localFilePath, 'rb');
            if ($stream === false) {
                throw new InvalidArgumentException('Gagal membaca berkas lokal untuk disimpan.');
            }
            try {
                Storage::disk($disk)->writeStream($path, $stream);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            $asset = Asset::query()->create([
                'uuid' => $uuid,
                'user_id' => $lockedUser->id,
                'project_id' => $project?->id,
                'kind' => $kind,
                'disk' => $disk,
                'path' => $path,
                'mime' => $mime,
                'size_bytes' => $sizeBytes,
                'width' => $width,
                'height' => $height,
                'duration_ms' => $durationMs,
                'source' => $source,
                'meta' => $meta,
            ]);

            $lockedUser->storage_used_bytes += $sizeBytes;
            $lockedUser->save();

            return $asset;
        });

        if (
            ! $skipAutoBackup
            && in_array($kind, [AssetKind::Render, AssetKind::Audio, AssetKind::Video], true)
            && $user->driveConnection()->where('auto_backup', true)->exists()
        ) {
            BackupAssetToDriveJob::dispatch($asset->id)->afterCommit();
        }

        return $asset;
    }

    public function signedUrl(Asset $asset, bool $absolute = false): string
    {
        $ttlMinutes = (int) config('studio.storage.signed_url_ttl_minutes', 5);
        $disk = Storage::disk($asset->disk);

        if ($asset->disk === 's3') {
            return $disk->temporaryUrl($asset->path, now()->addMinutes($ttlMinutes));
        }

        return URL::temporarySignedRoute(
            'api.assets.download',
            now()->addMinutes($ttlMinutes),
            ['asset' => $asset->uuid],
            absolute: $absolute,
        );
    }

    private function assertSafeFilename(string $originalName): void
    {
        $parts = explode('.', strtolower($originalName));
        if (count($parts) > 2) {
            foreach (array_slice($parts, 1, -1) as $midExt) {
                if (in_array($midExt, self::DANGEROUS_EXTENSIONS, true)) {
                    throw new InvalidArgumentException('Nama berkas mengandung ekstensi ganda yang tidak aman.');
                }
            }
        }

        $lastExt = $parts[count($parts) - 1] ?? '';
        if (in_array($lastExt, self::DANGEROUS_EXTENSIONS, true)) {
            throw new InvalidArgumentException('Ekstensi berkas tidak diizinkan.');
        }
    }

    private function extensionFromMime(string $mime): string
    {
        return match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'audio/wav', 'audio/x-wav' => 'wav',
            'audio/mp4', 'audio/x-m4a' => 'm4a',
            'audio/ogg' => 'ogg',
            'video/mp4' => 'mp4',
            'video/webm' => 'webm',
            default => 'mp3',
        };
    }
}
