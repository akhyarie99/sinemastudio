<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Project;
use Illuminate\Console\Command;

final class PurgeDeletedCommand extends Command
{
    protected $signature = 'projects:purge-deleted';

    protected $description = 'Menghapus permanen proyek yang telah berada di tempat sampah lebih dari 30 hari';

    public function handle(): int
    {
        $days = (int) config('studio.storage.trash_retention_days', 30);
        $cutoff = now()->subDays($days);

        $count = Project::onlyTrashed()
            ->where('deleted_at', '<=', $cutoff)
            ->forceDelete();

        $this->info("Berhasil membersihkan {$count} proyek kadaluwarsa.");

        return self::SUCCESS;
    }
}
