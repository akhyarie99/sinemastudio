<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Music\Loop\MusicLoopRenderer;
use App\Models\MusicLoopJob;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class RunMusicLoopJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(
        public readonly int $musicLoopJobId,
    ) {
        $this->onQueue('music');
    }

    public function handle(MusicLoopRenderer $renderer): void
    {
        /** @var MusicLoopJob|null $job */
        $job = MusicLoopJob::query()->find($this->musicLoopJobId);
        if ($job === null) {
            return;
        }

        $job->forceFill([
            'status' => 'processing',
            'progress' => 3,
            'stage_message' => 'Memulai proses rendering loop...',
            'started_at' => now(),
            'error_message' => null,
        ])->save();

        try {
            $renderer->process($job);
        } catch (Throwable $e) {
            Log::warning("MusicLoopJob #{$job->id} ({$job->uuid}) gagal: ".$e->getMessage());
            $job->forceFill([
                'status' => 'failed',
                'stage_message' => 'Render gagal.',
                'error_message' => $e->getMessage(),
            ])->save();
        }
    }

    public function failed(Throwable $e): void
    {
        $job = MusicLoopJob::query()->find($this->musicLoopJobId);
        if ($job === null || $job->status === 'completed') {
            return;
        }

        Log::warning("MusicLoopJob #{$job->id} ({$job->uuid}) failed(): ".$e->getMessage());
        $job->forceFill([
            'status' => 'failed',
            'stage_message' => 'Render gagal atau terhenti di worker.',
            'error_message' => $e->getMessage(),
        ])->save();
    }
}
