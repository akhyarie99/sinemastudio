<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Autopilot\AutopilotRunnerService;
use Illuminate\Console\Command;

final class AutopilotTickCommand extends Command
{
    protected $signature = 'autopilot:tick';

    protected $description = 'Dispatch due autopilot content schedule items and resume quota-waiting renders.';

    public function handle(AutopilotRunnerService $runner): int
    {
        $resumed = $runner->resumeAwaitingQuotaItems();
        $dispatched = $runner->dispatchDueItems();

        $this->info("Autopilot tick: {$dispatched} item dimulai, {$resumed} item menunggu kuota dilanjutkan.");

        return self::SUCCESS;
    }
}
