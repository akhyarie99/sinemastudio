<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\ContentScheduleItem;
use App\Services\Autopilot\AutopilotRunnerService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

final class RunAutopilotItemJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(
        public readonly int $scheduleItemId,
        public readonly bool $forceChain = false,
        public readonly bool $renderOnly = false,
    ) {
        $this->onQueue('default');
    }

    public function handle(AutopilotRunnerService $runner): void
    {
        $item = ContentScheduleItem::query()->find($this->scheduleItemId);
        if ($item === null) {
            return;
        }

        $runner->executeItem($item, $this->forceChain, $this->renderOnly);
    }
}
