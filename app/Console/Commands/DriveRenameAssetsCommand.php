<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Asset;
use App\Services\Storage\AssetFilenameResolver;
use App\Services\Storage\GoogleDriveService;
use Illuminate\Console\Command;
use Throwable;

class DriveRenameAssetsCommand extends Command
{
    protected $signature = 'drive:rename-assets {--user= : Batasi ke user ID tertentu} {--dry-run : Simulasikan tanpa mengubah Google Drive}';

    protected $description = 'Ubah nama file yang sudah ter-backup di Google Drive agar mengikuti judul lagu/VO/proyek, bukan nama UUID acak.';

    public function handle(GoogleDriveService $driveService, AssetFilenameResolver $resolver): int
    {
        $userId = $this->option('user');
        $dryRun = (bool) $this->option('dry-run');

        $query = Asset::query()
            ->with(['user.driveConnection', 'project'])
            ->whereNotNull('drive_file_id')
            ->where('drive_file_id', '!=', '')
            ->orderBy('id');

        if ($userId !== null && $userId !== '') {
            $query->where('user_id', (int) $userId);
        }

        $renamed = 0;
        $unchanged = 0;
        $missing = 0;
        $failed = 0;

        $query->chunkById(100, function ($assets) use ($driveService, $resolver, $dryRun, &$renamed, &$unchanged, &$missing, &$failed): void {
            foreach ($assets as $asset) {
                $conn = $asset->user?->driveConnection;
                $fileId = (string) $asset->drive_file_id;
                if ($conn === null || $fileId === '') {
                    $missing++;

                    continue;
                }

                $desired = $resolver->resolveFilename($asset);
                if ($desired === '' || $desired === basename($asset->path)) {
                    $unchanged++;

                    continue;
                }

                if ($dryRun) {
                    $this->line("[DRY-RUN] Asset #{$asset->id} ({$fileId}) -> {$desired}");
                    $renamed++;

                    continue;
                }

                try {
                    $status = $driveService->renameFileIfNeeded($conn, $fileId, $desired);
                    if ($status === 'renamed') {
                        $renamed++;
                        $this->line("Renamed Asset #{$asset->id} ({$fileId}) -> {$desired}");
                    } elseif ($status === 'unchanged') {
                        $unchanged++;
                    } else {
                        $missing++;
                    }
                } catch (Throwable $e) {
                    $failed++;
                    $this->warn("Failed Asset #{$asset->id} ({$fileId}): ".$e->getMessage());
                }
            }
        });

        $this->info("Selesai: renamed={$renamed}, unchanged={$unchanged}, missing={$missing}, failed={$failed}");

        return self::SUCCESS;
    }
}
