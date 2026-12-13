<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Asset;
use App\Services\Storage\DriveArchiveService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

final class BackupAssetToDriveJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 2;

    public int $timeout = 240;

    public function __construct(
        public readonly int $assetId,
    ) {
        $this->onQueue('default');
    }

    public function handle(DriveArchiveService $archiveService): void
    {
        $asset = Asset::query()->with(['user.driveConnection', 'project.series'])->find($this->assetId);
        if ($asset === null || ! $asset->user->driveConnection?->auto_backup) {
            return;
        }

        $backedUp = $archiveService->backupAsset($asset);
        if ($backedUp && (int) $asset->user->driveConnection->retention_days === 0) {
            $archiveService->purgeExpiredLocalFiles($asset->user, overrideRetentionDays: 0);
        }
    }
}
