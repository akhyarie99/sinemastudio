<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Music\Dispatcher\MusicDispatcher;
use App\Models\MusicGeneration;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class DispatchMugenTasksJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 2;

    public int $timeout = 600;

    public int $uniqueFor = 5;

    public function handle(MusicDispatcher $dispatcher): void
    {
        $dispatcher->tick(dispatchNew: true);

        $hasMorePending = MusicGeneration::query()
            ->whereIn('status', array_merge(['queued'], MusicGeneration::ACTIVE_MUGEN_STATUSES))
            ->exists();

        if ($hasMorePending) {
            $delay = max(4, (int) config('music.mugen.poll_interval_seconds', 8));
            self::dispatch()->onQueue('music')->delay(now()->addSeconds($delay));
        }
    }
}
