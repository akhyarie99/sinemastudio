<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\YouTube\YouTubeDispatcherService;
use Illuminate\Console\Command;

class YouTubeDispatchCommand extends Command
{
    protected $signature = 'youtube:dispatch';

    protected $description = 'Dispatch queued YouTube video uploads that are due according to schedule & daily limits';

    public function handle(YouTubeDispatcherService $dispatcher): int
    {
        $count = $dispatcher->dispatchDue();
        $this->info("Dispatched {$count} YouTube upload job(s).");

        return self::SUCCESS;
    }
}
