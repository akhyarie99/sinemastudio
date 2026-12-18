<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Enums\AssetKind;
use App\Models\Asset;
use App\Models\User;
use App\Models\UserDriveConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

final class DriveArchiveService
{
    public function __construct(
        private readonly GoogleDriveService $driveService,
    ) {
    }

    public function backupAsset(Asset $asset): bool
    {
        if (! empty($asset->drive_file_id) || $asset->purged_from_vps_at !== null) {
            return false;
        }

        $user = $asset->user;
        $conn = $user->driveConnection;
        if ($conn === null) {
            return false;
        }

        $disk = Storage::disk($asset->disk);
        if (! $disk->exists($asset->path)) {
            return false;
        }

        try {
            $projectTitle = $asset->project !== null ? $asset->project->title : 'Umum';
            $uploaded = $this->driveService->uploadAsset($conn, $asset, $projectTitle);

            $asset->forceFill([
                'drive_file_id' => $uploaded['file_id'],
                'drive_web_url' => $uploaded['web_url'],
                'backed_up_at' => now(),
            ])->save();

            $conn->forceFill([
                'last_synced_at' => now(),
                'last_error' => null,
            ])->save();

            return true;
        } catch (Throwable $e) {
            Log::warning('Drive backup failed for asset '.$asset->id.': '.$e->getMessage());
            $conn->forceFill(['last_error' => $e->getMessage()])->save();

            return false;
        }
    }

    /**
     * Backup all unbacked user assets (focusing on renders, audio, videos, and images).
     *
     * @return array{uploaded: int, skipped: int, failed: int}
     */
    public function backupUserAssets(User $user, int $limit = 100): array
    {
        $conn = $user->driveConnection;
        if ($conn === null) {
            return ['uploaded' => 0, 'skipped' => 0, 'failed' => 0];
        }

        $assets = Asset::query()
            ->with('project')
            ->where('user_id', $user->id)
            ->whereNull('drive_file_id')
            ->whereNull('purged_from_vps_at')
            ->whereIn('kind', [AssetKind::Render, AssetKind::Audio, AssetKind::Video, AssetKind::Image])
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $uploaded = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($assets as $asset) {
            if (! Storage::disk($asset->disk)->exists($asset->path)) {
                $skipped++;

                continue;
            }

            if ($this->backupAsset($asset)) {
                $uploaded++;
            } else {
                $failed++;
            }
        }

        return ['uploaded' => $uploaded, 'skipped' => $skipped, 'failed' => $failed];
    }

    /**
     * Delete local VPS files ONLY for assets confirmed backed up on Google Drive and older than retention_days.
     *
     * @return array{purged: int, freed_bytes: int, skipped_unverified: int}
     */
    public function purgeExpiredLocalFiles(?User $onlyUser = null, ?int $overrideRetentionDays = null): array
    {
        $connQuery = UserDriveConnection::query()->with('user');
        if ($onlyUser !== null) {
            $connQuery->where('user_id', $onlyUser->id);
        }

        $purged = 0;
        $freedBytes = 0;
        $skippedUnverified = 0;

        foreach ($connQuery->get() as $conn) {
            $rawRetention = $overrideRetentionDays ?? ($conn->retention_days !== null
                ? (int) $conn->retention_days
                : (int) config('studio.storage.drive_retention_days', 7));
            $retentionDays = max(0, $rawRetention);
            $cutoff = $retentionDays === 0 ? now()->addSecond() : now()->subDays($retentionDays);

            $candidates = Asset::query()
                ->where('user_id', $conn->user_id)
                ->whereNotNull('drive_file_id')
                ->whereNull('purged_from_vps_at')
                ->where('created_at', '<=', $cutoff)
                ->orderBy('id')
                ->get();

            foreach ($candidates as $asset) {
                $freed = $this->purgeVerifiedAssetFromVps($conn, $asset);
                if ($freed === null) {
                    $skippedUnverified++;

                    continue;
                }

                $purged++;
                $freedBytes += $freed;
            }
        }

        return [
            'purged' => $purged,
            'freed_bytes' => $freedBytes,
            'skipped_unverified' => $skippedUnverified,
        ];
    }

    public function rearchiveAssetToDriveOnly(Asset $asset): bool
    {
        $conn = $asset->user?->driveConnection;
        if ($conn === null || empty($asset->drive_file_id)) {
            return false;
        }

        return $this->purgeVerifiedAssetFromVps($conn, $asset) !== null;
    }

    private function purgeVerifiedAssetFromVps(UserDriveConnection $conn, Asset $asset): ?int
    {
        $fileId = (string) $asset->drive_file_id;
        if ($fileId === '' || ! $this->driveService->verifyFileExists($conn, $fileId)) {
            return null;
        }

        $disk = Storage::disk($asset->disk);
        if ($disk->exists($asset->path)) {
            $disk->delete($asset->path);
        }

        $bytesToFree = max(0, (int) $asset->size_bytes);

        DB::transaction(function () use ($asset, $conn, $bytesToFree): void {
            $wasPurged = $asset->purged_from_vps_at !== null;
            $asset->forceFill([
                'purged_from_vps_at' => now(),
            ])->save();

            if (! $wasPurged && $bytesToFree > 0) {
                /** @var User|null $lockedUser */
                $lockedUser = User::query()->whereKey($conn->user_id)->lockForUpdate()->first();
                if ($lockedUser !== null) {
                    $lockedUser->storage_used_bytes = max(0, $lockedUser->storage_used_bytes - $bytesToFree);
                    $lockedUser->save();
                }
            }
        });

        return $bytesToFree;
    }

    public function restoreAssetFromDrive(Asset $asset): bool
    {
        if (empty($asset->drive_file_id)) {
            return false;
        }

        $disk = Storage::disk($asset->disk);
        if ($asset->purged_from_vps_at === null && $disk->exists($asset->path)) {
            return true;
        }

        $conn = $asset->user->driveConnection;
        if ($conn === null) {
            return false;
        }

        if ($asset->disk === 'local') {
            $targetPath = $disk->path($asset->path);
            $partPath = $targetPath.'.part_'.Str::random(6);
            $byteSize = $this->driveService->downloadFileToPath($conn, (string) $asset->drive_file_id, $partPath);
            File::ensureDirectoryExists(dirname($targetPath));
            if (! @rename($partPath, $targetPath)) {
                @unlink($partPath);

                return false;
            }
        } else {
            $tmpPath = storage_path('app/private/tmp_restore_'.Str::uuid());
            $byteSize = $this->driveService->downloadFileToPath($conn, (string) $asset->drive_file_id, $tmpPath);
            $stream = fopen($tmpPath, 'rb');
            if ($stream === false) {
                @unlink($tmpPath);

                return false;
            }
            try {
                $disk->writeStream($asset->path, $stream);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
                @unlink($tmpPath);
            }
        }

        DB::transaction(function () use ($asset, $byteSize): void {
            $wasPurged = $asset->purged_from_vps_at !== null;
            $asset->forceFill([
                'purged_from_vps_at' => null,
                'size_bytes' => $byteSize,
            ])->save();

            if ($wasPurged) {
                /** @var User|null $lockedUser */
                $lockedUser = User::query()->whereKey($asset->user_id)->lockForUpdate()->first();
                if ($lockedUser !== null) {
                    $lockedUser->storage_used_bytes += $byteSize;
                    $lockedUser->save();
                }
            }
        });

        return true;
    }
}
