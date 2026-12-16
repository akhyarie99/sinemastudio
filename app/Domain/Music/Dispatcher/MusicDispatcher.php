<?php

declare(strict_types=1);

namespace App\Domain\Music\Dispatcher;

use App\Domain\Music\Actions\DownloadMusicFiles;
use App\Domain\Music\Actions\RefundMusicGeneration;
use App\Domain\Music\Mugen\MugenApiException;
use App\Domain\Music\Mugen\MugenClient;
use App\Domain\Music\Settings\MusicSettingsService;
use App\Models\MusicAlbumTrack;
use App\Models\MusicGeneration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class MusicDispatcher
{
    public function __construct(
        private readonly MusicSettingsService $settings,
        private readonly MugenClient $mugenClient,
        private readonly DownloadMusicFiles $downloader,
        private readonly RefundMusicGeneration $refundAction,
    ) {
    }

    /**
     * Execute one dispatcher tick: handle timeouts, poll active MuGen tasks, and submit queued tasks up to max_parallel.
     *
     * @return array{timed_out: int, polled: int, completed: int, failed: int, submitted: int, paused: bool}
     */
    public function tick(bool $dispatchNew = true): array
    {
        $stats = [
            'timed_out' => 0,
            'polled' => 0,
            'completed' => 0,
            'failed' => 0,
            'submitted' => 0,
            'paused' => $this->settings->isPaused(),
        ];

        $activeTasks = MusicGeneration::query()
            ->whereIn('status', MusicGeneration::ACTIVE_MUGEN_STATUSES)
            ->whereNotNull('mugen_task_id')
            ->orderBy('submitted_at')
            ->get();

        foreach ($activeTasks as $gen) {
            $stats['polled']++;
            $result = $this->pollTask($gen);
            if ($result === 'completed') {
                $stats['completed']++;
            } elseif ($result === 'failed') {
                $stats['failed']++;
            }
        }

        // Check timeouts AFTER polling active tasks so completed/downloadable tracks aren't unfairly expired
        $stats['timed_out'] = $this->expireTimedOutTasks();

        if (! $dispatchNew || $this->settings->isPaused() || ! $this->settings->hasApiKey() || ! $this->settings->isEnabled()) {
            $stats['paused'] = $this->settings->isPaused();

            return $stats;
        }

        $maxParallel = $this->settings->maxParallel();
        $activeCount = MusicGeneration::query()
            ->whereIn('status', MusicGeneration::IN_FLIGHT_SUBMIT_STATUSES)
            ->count();

        $slots = max(0, $maxParallel - $activeCount);

        for ($i = 0; $i < $slots; $i++) {
            $submitted = $this->submitNextQueued();
            if ($submitted === null) {
                break;
            }
            if ($submitted === true) {
                $stats['submitted']++;
            } else {
                // Critical pause or rate limit hit
                break;
            }
        }

        $stats['paused'] = $this->settings->isPaused();

        return $stats;
    }

    private function expireTimedOutTasks(): int
    {
        $timeoutMinutes = max(5, (int) config('music.mugen.timeout_minutes', 20));
        $cutoff = now()->subMinutes($timeoutMinutes);

        $stale = MusicGeneration::query()
            ->whereIn('status', MusicGeneration::ACTIVE_MUGEN_STATUSES)
            ->where('submitted_at', '<', $cutoff)
            ->get();

        $count = 0;
        foreach ($stale as $gen) {
            $firstReady = $gen->files()->whereNotNull('asset_id')->orderBy('variant')->first();
            if ($firstReady !== null) {
                $gen->forceFill([
                    'status' => 'completed',
                    'progress' => 100,
                    'completed_at' => $gen->completed_at ?? now(),
                    'error_message' => null,
                ])->save();

                if ($gen->album_track_id !== null) {
                    $track = MusicAlbumTrack::query()->find($gen->album_track_id);
                    if ($track !== null) {
                        $track->forceFill([
                            'selected_music_file_id' => $track->selected_music_file_id ?? $firstReady->id,
                            'status' => 'music_ready',
                        ])->save();
                    }
                }

                $count++;
                continue;
            }

            $gen->forceFill([
                'status' => 'failed',
                'error_message' => "Proses MuGen melebihi batas waktu {$timeoutMinutes} menit. Kredit dikembalikan otomatis.",
            ])->save();

            $this->markAlbumTrackFailed($gen);
            $this->refundAction->handle($gen, 'Timeout antrean MuGen');
            $count++;
        }

        return $count;
    }

    private function pollTask(MusicGeneration $gen): string
    {
        try {
            $payload = $this->mugenClient->taskStatus((string) $gen->mugen_task_id);
        } catch (MugenApiException $e) {
            if ($e->criticalAuthError) {
                $this->settings->pause('Koneksi MuGen bermasalah (HTTP '.$e->statusCode.'): '.$e->getMessage());

                return 'paused';
            }

            if ($e->statusCode === 404) {
                $gen->forceFill([
                    'status' => 'failed',
                    'error_message' => 'Task MuGen tidak ditemukan atau kedaluwarsa (HTTP 404).',
                ])->save();
                $this->markAlbumTrackFailed($gen);
                $this->refundAction->handle($gen, 'Task tidak ditemukan di MuGen');

                return 'failed';
            }

            Log::warning('Mugen poll transient error', ['gen_id' => $gen->id, 'error' => $e->getMessage()]);

            return 'active';
        } catch (Throwable $e) {
            Log::warning('Mugen poll unexpected error', ['gen_id' => $gen->id, 'error' => $e->getMessage()]);

            return 'active';
        }

        $remoteStatus = strtolower(trim((string) ($payload['status'] ?? 'pending')));
        $progress = isset($payload['progress']) ? max(0, min(95, (int) $payload['progress'])) : $gen->progress;

        if (in_array($remoteStatus, ['failed', 'error', 'cancelled'], true)) {
            $msg = trim((string) ($payload['error_msg'] ?? $payload['error'] ?? $payload['message'] ?? ''))
                ?: 'MuGen gagal memproses lagu.';
            $gen->forceFill([
                'status' => 'failed',
                'error_message' => $msg,
            ])->save();
            $this->markAlbumTrackFailed($gen);
            $this->refundAction->handle($gen, $msg);

            return 'failed';
        }

        if (in_array($remoteStatus, ['ready', 'completed', 'done', 'succeeded'], true)) {
            try {
                $count = $this->downloader->handle($gen, $payload);

                return $count > 0 ? 'completed' : 'failed';
            } catch (MugenApiException $e) {
                $gen->forceFill([
                    'status' => $e->retryable ? 'downloading' : 'failed',
                    'error_message' => $e->getMessage(),
                ])->save();

                if (! $e->retryable) {
                    $this->markAlbumTrackFailed($gen);
                    $this->refundAction->handle($gen, $e->getMessage());

                    return 'failed';
                }

                return 'active';
            } catch (Throwable $e) {
                $msg = trim($e->getMessage()) ?: 'Gagal menyimpan berkas audio MuGen.';
                Log::error('MuGen download/save failed for generation', [
                    'gen_id' => $gen->id,
                    'error' => $msg,
                ]);
                $gen->forceFill([
                    'status' => 'failed',
                    'error_message' => $msg,
                ])->save();
                $this->markAlbumTrackFailed($gen);
                $this->refundAction->handle($gen, $msg);

                return 'failed';
            }
        }

        $mappedStatus = $remoteStatus === 'processing' ? 'processing' : 'pending';
        $gen->forceFill([
            'status' => $mappedStatus,
            'progress' => max($gen->progress, $progress, $mappedStatus === 'processing' ? 40 : 15),
        ])->save();

        return 'active';
    }

    /**
     * Atomically claim oldest queued generation and submit to MuGen.
     * Returns true if submitted, false if halted/error, null if queue is empty.
     */
    private function submitNextQueued(): ?bool
    {
        /** @var MusicGeneration|null $gen */
        $gen = DB::transaction(function (): ?MusicGeneration {
            $candidate = MusicGeneration::query()
                ->where('status', 'queued')
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if ($candidate === null) {
                return null;
            }

            $candidate->forceFill([
                'status' => 'submitting',
                'attempts' => $candidate->attempts + 1,
                'progress' => 10,
            ])->save();

            return $candidate;
        });

        if ($gen === null) {
            return null;
        }

        try {
            $payload = array_filter([
                'mode' => $gen->mode,
                'title' => $gen->title,
                'prompt' => $gen->mode === 'prompt' ? $gen->prompt : null,
                'lyrics' => $gen->mode === 'lyrics' && ! $gen->is_instrumental ? $gen->lyrics : null,
                'styles' => $gen->styles,
                'is_instrumental' => $gen->is_instrumental,
            ], static fn (mixed $v): bool => $v !== null && $v !== '');

            $payload['is_instrumental'] = $gen->is_instrumental;

            $res = $this->mugenClient->generate($payload);
            $taskId = trim((string) ($res['task_id'] ?? $res['id'] ?? ''));

            if ($taskId === '') {
                throw new MugenApiException('MuGen tidak mengembalikan task_id.', statusCode: 502, retryable: true);
            }

            $gen->forceFill([
                'mugen_task_id' => $taskId,
                'status' => 'pending',
                'progress' => 15,
                'submitted_at' => now(),
                'error_message' => null,
            ])->save();

            if ($gen->album_track_id !== null) {
                MusicAlbumTrack::query()
                    ->whereKey($gen->album_track_id)
                    ->update(['status' => 'music_generating']);
            }

            return true;
        } catch (MugenApiException $e) {
            if ($e->criticalAuthError || $e->quotaExhausted) {
                $gen->forceFill([
                    'status' => 'queued',
                    'error_message' => $e->getMessage(),
                ])->save();

                $prefix = $e->quotaExhausted ? 'Kuota MuGen habis' : 'Auth MuGen bermasalah (HTTP '.$e->statusCode.')';
                $this->settings->pause("{$prefix}: {$e->getMessage()}");

                return false;
            }

            if ($e->retryable && $gen->attempts < 3) {
                $gen->forceFill([
                    'status' => 'queued',
                    'error_message' => 'Menunggu antrean ulang MuGen: '.$e->getMessage(),
                ])->save();

                return false;
            }

            $gen->forceFill([
                'status' => 'failed',
                'error_message' => $e->getMessage(),
            ])->save();

            $this->markAlbumTrackFailed($gen);
            $this->refundAction->handle($gen, $e->getMessage());

            return true;
        }
    }

    private function markAlbumTrackFailed(MusicGeneration $gen): void
    {
        if ($gen->album_track_id !== null) {
            MusicAlbumTrack::query()
                ->whereKey($gen->album_track_id)
                ->update(['status' => 'planned']);
        }
    }
}
