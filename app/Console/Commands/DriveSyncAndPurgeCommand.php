<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Models\UserDriveConnection;
use App\Services\Storage\DriveArchiveService;
use Illuminate\Console\Command;

final class DriveSyncAndPurgeCommand extends Command
{
    protected $signature = 'drive:sync-archive {--days= : Override retention days before local VPS deletion}';

    protected $description = 'Backup unarchived user assets to connected Google Drive and purge expired local VPS files.';

    public function handle(DriveArchiveService $archiveService): int
    {
        $uploadedTotal = 0;
        $connections = UserDriveConnection::query()->with('user')->where('auto_backup', true)->get();

        foreach ($connections as $conn) {
            if ($conn->user instanceof User) {
                $res = $archiveService->backupUserAssets($conn->user, 200);
                $uploadedTotal += $res['uploaded'];
            }
        }

        $override = $this->option('days') !== null ? max(1, (int) $this->option('days')) : null;
        $purgeRes = $archiveService->purgeExpiredLocalFiles(overrideRetentionDays: $override);
        $freedMb = round($purgeRes['freed_bytes'] / (1024 * 1024), 2);

        $this->info(
            "Drive sync selesai: {$uploadedTotal} aset di-backup, "
            ."{$purgeRes['purged']} berkas kedaluwarsa dihapus dari VPS ({$freedMb} MB dibebaskan).",
        );

        return self::SUCCESS;
    }
}
