<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\YoutubePublishJob;
use App\Services\Storage\DriveArchiveService;
use App\Services\YouTube\YouTubeApiService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

final class UploadToYouTubeJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(
        public readonly int $publishJobId,
    ) {
        $this->onQueue('default');
    }

    public function handle(YouTubeApiService $ytApi, DriveArchiveService $driveArchive): void
    {
        /** @var YoutubePublishJob|null $job */
        $job = YoutubePublishJob::query()
            ->with(['channel', 'videoAsset', 'thumbnailAsset'])
            ->find($this->publishJobId);

        if ($job === null || in_array($job->status, ['completed', 'cancelled'], true)) {
            return;
        }

        $channel = $job->channel;
        $videoAsset = $job->videoAsset;
        if ($channel === null || $videoAsset === null) {
            $job->forceFill([
                'status' => 'failed',
                'error_message' => 'Channel YouTube atau aset video tidak ditemukan.',
            ])->save();

            return;
        }

        $job->forceFill([
            'status' => 'uploading',
            'progress' => 5,
            'started_at' => now(),
            'error_message' => null,
        ])->save();

        try {
            $videoDisk = Storage::disk($videoAsset->disk);
            $videoWasArchived = $videoAsset->isArchivedToDrive() || (! $videoDisk->exists($videoAsset->path) && ! empty($videoAsset->drive_file_id));
            if (! $videoDisk->exists($videoAsset->path)) {
                if (! empty($videoAsset->drive_file_id)) {
                    $job->forceFill(['progress' => 8])->save();
                    $driveArchive->restoreAssetFromDrive($videoAsset);
                    $videoAsset->refresh();
                }
            }

            if (! $videoDisk->exists($videoAsset->path)) {
                throw new \RuntimeException('Berkas video tidak tersedia di server lokal maupun Google Drive.');
            }

            $localVideoPath = $videoDisk->path($videoAsset->path);
            $localThumbPath = null;
            $thumbWasArchived = false;

            if ($job->thumbnailAsset !== null) {
                $thumbDisk = Storage::disk($job->thumbnailAsset->disk);
                $thumbWasArchived = $job->thumbnailAsset->isArchivedToDrive() || (! $thumbDisk->exists($job->thumbnailAsset->path) && ! empty($job->thumbnailAsset->drive_file_id));
                if (! $thumbDisk->exists($job->thumbnailAsset->path) && ! empty($job->thumbnailAsset->drive_file_id)) {
                    $driveArchive->restoreAssetFromDrive($job->thumbnailAsset);
                    $job->thumbnailAsset->refresh();
                }
                if ($thumbDisk->exists($job->thumbnailAsset->path)) {
                    $localThumbPath = $thumbDisk->path($job->thumbnailAsset->path);
                }
            }

            $result = $ytApi->uploadVideo(
                channel: $channel,
                job: $job,
                localVideoPath: $localVideoPath,
                localThumbnailPath: $localThumbPath,
                onProgress: function (int $pct) use ($job): void {
                    $job->forceFill(['progress' => $pct])->save();
                },
            );

            $job->forceFill([
                'status' => 'completed',
                'progress' => 100,
                'youtube_video_id' => $result['video_id'],
                'youtube_url' => $result['url'],
                'effective_privacy' => $result['effective_privacy'],
                'error_message' => $result['note'],
                'uploaded_at' => now(),
            ])->save();

            $channel->forceFill([
                'last_uploaded_at' => now(),
                'last_error' => null,
            ])->save();

            // Clean temporary VPS copies pulled from Google Drive right after YouTube upload finishes
            if ($videoWasArchived) {
                $driveArchive->rearchiveAssetToDriveOnly($videoAsset->fresh() ?? $videoAsset);
            }
            if ($thumbWasArchived && $job->thumbnailAsset !== null) {
                $driveArchive->rearchiveAssetToDriveOnly($job->thumbnailAsset->fresh() ?? $job->thumbnailAsset);
            }
        } catch (Throwable $e) {
            Log::warning("UploadToYouTubeJob #{$job->id} gagal: ".$e->getMessage());
            $job->forceFill([
                'status' => 'failed',
                'progress' => 0,
                'retry_count' => $job->retry_count + 1,
                'error_message' => $e->getMessage(),
            ])->save();

            $channel->forceFill(['last_error' => $e->getMessage()])->save();
        }
    }
}
