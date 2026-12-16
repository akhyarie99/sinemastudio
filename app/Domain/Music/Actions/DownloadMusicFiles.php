<?php

declare(strict_types=1);

namespace App\Domain\Music\Actions;

use App\Domain\Music\Mugen\MugenApiException;
use App\Domain\Music\Mugen\MugenClient;
use App\Enums\AssetKind;
use App\Enums\AssetSource;
use App\Models\MusicAlbumTrack;
use App\Models\MusicFile;
use App\Models\MusicGeneration;
use App\Services\Studio\AssetService;
use Illuminate\Support\Str;

final class DownloadMusicFiles
{
    public function __construct(
        private readonly MugenClient $mugenClient,
        private readonly AssetService $assetService,
        private readonly RefundMusicGeneration $refundAction,
    ) {
    }

    /**
     * Download MuGen variant MP3s into Sinema Studio Asset storage.
     *
     * @param  array<string, mixed>|null  $taskPayload
     */
    public function handle(MusicGeneration $generation, ?array $taskPayload = null): int
    {
        $generation->loadMissing(['user', 'project', 'albumTrack']);
        $user = $generation->user;
        if ($user === null) {
            return 0;
        }

        if ($taskPayload === null) {
            if (empty($generation->mugen_task_id)) {
                throw new MugenApiException('mugen_task_id belum tersedia untuk unduh ulang.', statusCode: 400);
            }
            $taskPayload = $this->mugenClient->taskStatus((string) $generation->mugen_task_id);
        }

        $rawFiles = is_array($taskPayload['files'] ?? null) ? array_values($taskPayload['files']) : [];
        if ($rawFiles === []) {
            $singleFileId = trim((string) ($taskPayload['file_id'] ?? ''));
            if ($singleFileId !== '') {
                $rawFiles = [[
                    'file_id' => $singleFileId,
                    'download_url' => $taskPayload['download_url'] ?? null,
                    'duration_seconds' => $taskPayload['duration_seconds'] ?? null,
                ]];
            }
        }

        if ($rawFiles === []) {
            throw new MugenApiException('MuGen tidak mengembalikan daftar file audio.', statusCode: 502, retryable: true);
        }

        $generation->forceFill([
            'status' => 'downloading',
            'progress' => 92,
        ])->save();

        $downloadedCount = 0;
        $retentionDays = max(1, (int) config('music.mugen.file_retention_days', 2));
        $firstMusicFile = null;

        foreach ($rawFiles as $idx => $item) {
            if (! is_array($item)) {
                continue;
            }
            $variant = $idx + 1;
            $fileId = trim((string) ($item['file_id'] ?? $item['id'] ?? ''));
            if ($fileId === '') {
                continue;
            }

            $existing = MusicFile::query()
                ->where('music_generation_id', $generation->id)
                ->where('mugen_file_id', $fileId)
                ->first();

            if ($existing !== null && $existing->asset_id !== null) {
                $firstMusicFile ??= $existing;
                $downloadedCount++;
                continue;
            }

            $downloadUrl = isset($item['download_url']) ? (string) $item['download_url'] : null;
            $durationSeconds = $this->parseDurationSeconds($item);

            $bytes = $this->mugenClient->downloadFileBytes($fileId, $downloadUrl);

            $asset = $this->assetService->storeBytes(
                user: $user,
                bytes: $bytes,
                kind: AssetKind::Audio,
                source: AssetSource::Mugen,
                mime: 'audio/mpeg',
                extension: 'mp3',
                project: $generation->project,
                durationMs: $durationSeconds !== null ? $durationSeconds * 1000 : null,
                meta: [
                    'music_generation_uuid' => $generation->uuid,
                    'mugen_file_id' => $fileId,
                    'variant' => $variant,
                    'title' => $generation->title,
                ],
                bypassQuota: $user->isAdmin(),
            );

            $musicFile = MusicFile::query()->updateOrCreate(
                [
                    'music_generation_id' => $generation->id,
                    'mugen_file_id' => $fileId,
                ],
                [
                    'uuid' => $existing?->uuid ?? (string) Str::uuid(),
                    'asset_id' => $asset->id,
                    'variant' => $variant,
                    'mugen_download_url' => $downloadUrl,
                    'size_bytes' => strlen($bytes),
                    'duration_seconds' => $durationSeconds,
                    'downloaded_at' => now(),
                    'expires_at' => now()->addDays($retentionDays),
                ],
            );

            $firstMusicFile ??= $musicFile;
            if ($generation->album_track_id !== null && $firstMusicFile !== null) {
                MusicAlbumTrack::query()
                    ->whereKey($generation->album_track_id)
                    ->whereNull('selected_music_file_id')
                    ->update(['selected_music_file_id' => $firstMusicFile->id]);
            }
            $downloadedCount++;
        }

        if ($downloadedCount === 0) {
            $generation->forceFill([
                'status' => 'failed',
                'error_message' => 'Tidak ada file audio MuGen yang berhasil disimpan.',
            ])->save();

            $this->refundAction->handle($generation, 'File audio MuGen tidak tersedia.');

            return 0;
        }

        $generation->forceFill([
            'status' => 'completed',
            'progress' => 100,
            'completed_at' => now(),
            'error_message' => null,
        ])->save();

        if ($generation->album_track_id !== null && $firstMusicFile !== null) {
            /** @var MusicAlbumTrack|null $track */
            $track = MusicAlbumTrack::query()->find($generation->album_track_id);
            if ($track !== null) {
                $track->forceFill([
                    'selected_music_file_id' => $track->selected_music_file_id ?? $firstMusicFile->id,
                    'status' => 'music_ready',
                ])->save();
            }
        }

        return $downloadedCount;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function parseDurationSeconds(array $item): ?int
    {
        if (isset($item['duration_seconds']) && is_numeric($item['duration_seconds'])) {
            return max(1, (int) round((float) $item['duration_seconds']));
        }

        $raw = $item['duration'] ?? null;
        if ($raw === null || $raw === '') {
            return null;
        }

        if (is_numeric($raw)) {
            return max(1, (int) round((float) $raw));
        }

        if (is_string($raw) && preg_match('/^\s*(?:(\d+):)?(\d{1,2}):(\d{1,2})\s*$/', $raw, $m) === 1) {
            $hrs = $m[1] !== '' ? (int) $m[1] : 0;
            $mins = (int) $m[2];
            $secs = (int) $m[3];

            return max(1, ($hrs * 3600) + ($mins * 60) + $secs);
        }

        return null;
    }
}
