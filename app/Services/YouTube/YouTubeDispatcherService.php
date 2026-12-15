<?php

declare(strict_types=1);

namespace App\Services\YouTube;

use App\Jobs\UploadToYouTubeJob;
use App\Models\YoutubePublishJob;
use Illuminate\Support\Facades\DB;

final class YouTubeDispatcherService
{
    public function dispatchDue(?int $userId = null): int
    {
        $query = YoutubePublishJob::query()
            ->with('channel')
            ->where('status', 'queued')
            ->where('upload_trigger_at', '<=', now())
            ->orderBy('upload_trigger_at')
            ->limit(20);

        if ($userId !== null) {
            $query->where('user_id', $userId);
        }

        $dueJobs = $query->get();
        $dispatched = 0;

        foreach ($dueJobs as $job) {
            $channel = $job->channel;
            if ($channel === null) {
                continue;
            }

            // Never run two simultaneous uploads on the same channel, and respect daily upload limit.
            $alreadyUploading = YoutubePublishJob::query()
                ->where('youtube_channel_id', $channel->id)
                ->where('status', 'uploading')
                ->exists();

            if ($alreadyUploading) {
                continue;
            }

            $dailyLimit = max(1, (int) ($channel->daily_upload_limit ?: 5));
            $uploadedLast24h = YoutubePublishJob::query()
                ->where('youtube_channel_id', $channel->id)
                ->whereIn('status', ['completed', 'uploading'])
                ->where('updated_at', '>=', now()->subDay())
                ->count();

            if ($uploadedLast24h >= $dailyLimit) {
                continue;
            }

            $locked = DB::transaction(function () use ($job): ?YoutubePublishJob {
                $fresh = YoutubePublishJob::query()->whereKey($job->id)->lockForUpdate()->first();
                if ($fresh === null || $fresh->status !== 'queued') {
                    return null;
                }

                $fresh->forceFill([
                    'status' => 'uploading',
                    'progress' => 2,
                    'started_at' => now(),
                ])->save();

                return $fresh;
            });

            if ($locked !== null) {
                UploadToYouTubeJob::dispatch($locked->id);
                $dispatched++;
            }
        }

        return $dispatched;
    }
}
