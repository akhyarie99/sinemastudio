<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Music\Dispatcher\MusicDispatcher;
use App\Models\MusicGeneration;
use Illuminate\Console\Command;

class MugenDispatchCommand extends Command
{
    protected $signature = 'mugen:dispatch {--daemon : Jalankan terus dalam loop hingga dihentikan} {--sleep=8 : Detik jeda antar polling saat mode daemon}';

    protected $description = 'Sinkronkan antrean Musik AI (MuGen API): submit maksimal paralel, polling progres, download MP3, dan refund otomatis';

    public function handle(MusicDispatcher $dispatcher): int
    {
        $daemon = (bool) $this->option('daemon');
        $sleep = max(4, (int) $this->option('sleep'));

        do {
            $result = $dispatcher->tick(dispatchNew: true);

            if ($daemon || $result['submitted'] > 0 || $result['completed'] > 0 || $result['failed'] > 0 || $result['timed_out'] > 0) {
                $this->line(sprintf(
                    '[%s] submitted=%d polled=%d completed=%d failed=%d timed_out=%d paused=%s',
                    now()->format('H:i:s'),
                    $result['submitted'],
                    $result['polled'],
                    $result['completed'],
                    $result['failed'],
                    $result['timed_out'],
                    $result['paused'] ? 'yes' : 'no',
                ));
            }

            if ($daemon) {
                $hasWork = MusicGeneration::query()
                    ->whereIn('status', array_merge(['queued'], MusicGeneration::ACTIVE_MUGEN_STATUSES))
                    ->exists();
                sleep($hasWork ? $sleep : min(20, $sleep * 2));
            }
        } while ($daemon);

        return self::SUCCESS;
    }
}
