<?php

declare(strict_types=1);

namespace App\Domain\Music\Loop;

use App\Enums\AssetKind;
use App\Enums\AssetSource;
use App\Models\Asset;
use App\Models\MusicLoopJob;
use App\Models\User;
use App\Services\Storage\DriveArchiveService;
use App\Services\Studio\AssetService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Renders 1-cycle music relaxation videos (with Image-to-Video boomerang, built-in/custom overlays,
 * logo, ambience mix, and FFmpeg spectrum visualizer) and extends them via `-f concat -c copy`
 * to 1–10 hours with minimal CPU usage, plus optional automatic Google Drive offload & VPS cleanup.
 */
final class MusicLoopRenderer
{
    public function __construct(
        private readonly MusicLoopOverlayGenerator $overlayGenerator,
        private readonly MusicLoopElementGenerator $elementGenerator,
        private readonly AssetService $assetService,
        private readonly DriveArchiveService $driveArchive,
    ) {
    }

    /**
     * @param  callable(int $progress, string $stage): void|null  $onProgress
     */
    public function process(MusicLoopJob $job, ?callable $onProgress = null): MusicLoopJob
    {
        $user = $job->user()->firstOrFail();
        $cfg = is_array($job->config) ? $job->config : [];

        if ($job->source_mode === 'extend_video') {
            $sourceUuid = (string) ($cfg['source_video_asset_uuid'] ?? '');
            $sourceAsset = Asset::query()
                ->where('uuid', $sourceUuid)
                ->where('user_id', $user->id)
                ->first();
            if ($sourceAsset === null) {
                throw new RuntimeException('Berkas video sumber untuk diperpanjang tidak ditemukan.');
            }

            return $this->extendExistingVideo($job, $user, $sourceAsset, $onProgress);
        }

        return $this->composeAndExtend($job, $user, $cfg, $onProgress);
    }

    /**
     * @param  array<string, mixed>  $cfg
     * @param  callable(int $progress, string $stage): void|null  $onProgress
     */
    private function composeAndExtend(MusicLoopJob $job, User $user, array $cfg, ?callable $onProgress): MusicLoopJob
    {
        $report = static function (int $pct, string $msg) use ($job, $onProgress): void {
            $job->forceFill([
                'progress' => max(0, min(100, $pct)),
                'stage_message' => Str::limit($msg, 250, ''),
            ])->save();
            if ($onProgress !== null) {
                $onProgress($pct, $msg);
            }
        };

        $ffmpeg = (string) config('studio.render.ffmpeg_bin', 'ffmpeg');
        $aspect = (string) ($cfg['aspect_ratio'] ?? '16:9');
        [$width, $height] = $this->dimensionsFor($aspect, $job->render_profile);
        $targetSeconds = max(60, min(36000, $job->target_duration_minutes * 60));

        $visualUuid = (string) ($cfg['visual_asset_uuid'] ?? '');
        $visualAsset = Asset::query()->where('uuid', $visualUuid)->where('user_id', $user->id)->first();
        if ($visualAsset === null) {
            throw new RuntimeException('Asset visual (video/gambar) tidak ditemukan.');
        }

        $audioUuids = array_values(array_filter(array_map('strval', (array) ($cfg['audio_asset_uuids'] ?? []))));
        if ($audioUuids === []) {
            throw new RuntimeException('Pilih minimal 1 lagu atau unggah berkas musik terlebih dahulu.');
        }
        $audioAssets = Asset::query()
            ->where('user_id', $user->id)
            ->whereIn('uuid', $audioUuids)
            ->get()
            ->sortBy(fn (Asset $a): int => array_search($a->uuid, $audioUuids, true) ?: 0)
            ->values();
        if ($audioAssets->isEmpty()) {
            throw new RuntimeException('Berkas audio tidak ditemukan atau sudah dihapus.');
        }

        $workDir = storage_path('app/private/tmp_loop_'.Str::uuid());
        File::ensureDirectoryExists($workDir);

        try {
            $report(8, 'Mengunduh & menyiapkan sumber visual dan audio...');
            $localVisual = $this->materializeAsset($visualAsset, $workDir, 'visual_src');

            $localAudios = [];
            foreach ($audioAssets as $idx => $aAsset) {
                $localAudios[] = $this->materializeAsset($aAsset, $workDir, "audio_src_{$idx}");
            }

            $report(22, 'Menyusun siklus audio dasar (crossfade & ambience)...');
            $audioCyclePath = $this->buildBaseAudioCycle($ffmpeg, $localAudios, $cfg, $workDir);
            $cycleAudioSec = max(1.0, $this->probeDurationSeconds($ffmpeg, $audioCyclePath, 10.0));

            $builtInOverlays = array_values(array_filter(
                array_map('strval', (array) ($cfg['built_in_overlays'] ?? [])),
                fn (string $p): bool => in_array($p, MusicLoopOverlayGenerator::PRESETS, true),
            ));
            $customOverlayAsset = ! empty($cfg['custom_overlay_asset_uuid'])
                ? Asset::query()->where('uuid', (string) $cfg['custom_overlay_asset_uuid'])->where('user_id', $user->id)->first()
                : null;
            $logoAsset = ! empty($cfg['logo_asset_uuid'])
                ? Asset::query()->where('uuid', (string) $cfg['logo_asset_uuid'])->where('user_id', $user->id)->first()
                : null;
            $visualizerStyle = (string) ($cfg['visualizer_style'] ?? 'none');
            $hasVisualizer = in_array($visualizerStyle, ['bars', 'wave', 'cline'], true);
            $visualLoopMode = (string) ($cfg['visual_loop_mode'] ?? 'boomerang');

            $elementLayers = [];
            foreach (array_slice((array) ($cfg['element_layers'] ?? []), 0, 12) as $rawEl) {
                if (! is_array($rawEl)) {
                    continue;
                }
                $kind = (string) ($rawEl['kind'] ?? 'preset');
                if ($kind === 'preset') {
                    $preset = (string) ($rawEl['preset'] ?? '');
                    if (! isset(MusicLoopElementGenerator::PRESETS[$preset])) {
                        continue;
                    }
                    $rawEl['_asset'] = null;
                    $elementLayers[] = $rawEl;
                } elseif ($kind === 'custom' && ! empty($rawEl['asset_uuid'])) {
                    $elAsset = Asset::query()->where('uuid', (string) $rawEl['asset_uuid'])->where('user_id', $user->id)->first();
                    if ($elAsset !== null) {
                        $rawEl['_asset'] = $elAsset;
                        $elementLayers[] = $rawEl;
                    }
                }
            }

            $hasVisualModifiers = $builtInOverlays !== []
                || $customOverlayAsset !== null
                || $logoAsset !== null
                || $elementLayers !== []
                || $hasVisualizer
                || $visualAsset->kind === AssetKind::Image
                || $visualLoopMode === 'boomerang';

            $baseCyclePath = "{$workDir}/base_cycle.mp4";
            $canRawStreamCopy = $job->render_profile === 'stream_copy_raw' && ! $hasVisualModifiers;

            if ($canRawStreamCopy) {
                $report(45, 'Merangkai klip visual asli (Mode Ultra Instan tanpa encode ulang)...');
                $this->buildRawVisualStreamCycle($ffmpeg, $localVisual, $audioCyclePath, $cycleAudioSec, $baseCyclePath, $workDir);
            } else {
                $report(38, 'Menyiapkan klip loop visual 1x (Boomerang/Crossfade)...');
                $visualBasePath = $this->prepareVisualBaseClip(
                    $ffmpeg,
                    $localVisual,
                    $visualAsset->kind === AssetKind::Image,
                    $visualLoopMode,
                    $width,
                    $height,
                    $job->render_profile,
                    $workDir,
                );

                $report(55, 'Merender 1 siklus dasar (Overlay, Logo & Visualizer)...');
                $this->composeSingleCycleWithOverlays(
                    ffmpeg: $ffmpeg,
                    visualBasePath: $visualBasePath,
                    audioCyclePath: $audioCyclePath,
                    cycleDurationSec: $cycleAudioSec,
                    width: $width,
                    height: $height,
                    profile: $job->render_profile,
                    builtInOverlays: $builtInOverlays,
                    customOverlayAsset: $customOverlayAsset,
                    logoAsset: $logoAsset,
                    elementLayers: $elementLayers,
                    cfg: $cfg,
                    outPath: $baseCyclePath,
                    workDir: $workDir,
                );
            }

            $cycleActualSec = max(2.0, $this->probeDurationSeconds($ffmpeg, $baseCyclePath, $cycleAudioSec));
            $report(76, sprintf('Menggandakan video ke %d menit dengan FFmpeg Stream-Copy...', $job->target_duration_minutes));

            $finalMp4 = "{$workDir}/final_loop.mp4";
            $this->concatStreamCopyToTargetDuration($ffmpeg, $baseCyclePath, $cycleActualSec, $targetSeconds, $finalMp4, $workDir);

            return $this->finalizeOutput($job, $user, $finalMp4, $width, $height, $targetSeconds, $cfg, $report);
        } finally {
            File::deleteDirectory($workDir);
        }
    }

    /**
     * Extend a 1-cycle rendered video (e.g. from Visualizer Studio) to 1–10 hours via stream-copy.
     *
     * @param  callable(int $progress, string $stage): void|null  $onProgress
     */
    private function extendExistingVideo(MusicLoopJob $job, User $user, Asset $sourceAsset, ?callable $onProgress): MusicLoopJob
    {
        $report = static function (int $pct, string $msg) use ($job, $onProgress): void {
            $job->forceFill([
                'progress' => max(0, min(100, $pct)),
                'stage_message' => Str::limit($msg, 250, ''),
            ])->save();
            if ($onProgress !== null) {
                $onProgress($pct, $msg);
            }
        };

        $ffmpeg = (string) config('studio.render.ffmpeg_bin', 'ffmpeg');
        $targetSeconds = max(60, min(36000, $job->target_duration_minutes * 60));
        $cfg = is_array($job->config) ? $job->config : [];

        $workDir = storage_path('app/private/tmp_loop_ext_'.Str::uuid());
        File::ensureDirectoryExists($workDir);

        try {
            $report(18, 'Menyiapkan video 1 siklus dari Studio...');
            $srcPath = $this->materializeAsset($sourceAsset, $workDir, 'visualizer_cycle');
            $info = $this->probeStreamInfo($ffmpeg, $srcPath);
            $cycleSec = max(2.0, $info['duration_sec']);

            $normalized = "{$workDir}/normalized_cycle.mp4";
            if ($info['video_codec'] === 'h264' && str_ends_with(strtolower($srcPath), '.mp4')) {
                $normalized = $srcPath;
            } else {
                $report(35, 'Menyelaraskan format MP4 H.264/AAC untuk Stream-Copy...');
                $normProc = new Process([
                    $ffmpeg, '-y', '-i', $srcPath,
                    '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '24', '-pix_fmt', 'yuv420p', '-r', '24', '-g', '48',
                    '-c:a', 'aac', '-b:a', '128k', '-ar', '44100', '-ac', '2',
                    '-movflags', '+faststart',
                    $normalized,
                ]);
                $normProc->setTimeout(600);
                $normProc->run();
                if (! $normProc->isSuccessful() || ! is_file($normalized)) {
                    throw new RuntimeException('Gagal mengonversi video sumber untuk looping: '.trim($normProc->getErrorOutput()));
                }
                $cycleSec = max(2.0, $this->probeDurationSeconds($ffmpeg, $normalized, $cycleSec));
            }

            $report(65, sprintf('Menggandakan video ke %d menit dengan Stream-Copy (tanpa render ulang)...', $job->target_duration_minutes));
            $finalMp4 = "{$workDir}/final_extended.mp4";
            $this->concatStreamCopyToTargetDuration($ffmpeg, $normalized, $cycleSec, $targetSeconds, $finalMp4, $workDir);

            return $this->finalizeOutput(
                $job,
                $user,
                $finalMp4,
                $info['width'] ?: ($sourceAsset->width ?? 1280),
                $info['height'] ?: ($sourceAsset->height ?? 720),
                $targetSeconds,
                $cfg,
                $report,
            );
        } finally {
            File::deleteDirectory($workDir);
        }
    }

    /**
     * @param  array<string, mixed>  $cfg
     * @param  callable(int, string): void  $report
     */
    private function finalizeOutput(
        MusicLoopJob $job,
        User $user,
        string $finalMp4,
        int $width,
        int $height,
        int $targetSeconds,
        array $cfg,
        callable $report,
    ): MusicLoopJob {
        $autoDriveCleanup = (bool) ($cfg['auto_drive_cleanup'] ?? false);
        $hasDrive = $user->driveConnection()->exists();

        $report(88, 'Menyimpan berkas MP4 final ke penyimpanan studio...');
        $asset = $this->assetService->storeLocalFile(
            user: $user,
            localFilePath: $finalMp4,
            kind: AssetKind::Render,
            source: AssetSource::External,
            mime: 'video/mp4',
            extension: 'mp4',
            width: $width,
            height: $height,
            durationMs: $targetSeconds * 1000,
            meta: [
                'loop_job_uuid' => $job->uuid,
                'loop_title' => $job->title,
                'target_minutes' => $job->target_duration_minutes,
            ],
            bypassQuota: $autoDriveCleanup && $hasDrive,
            skipAutoBackup: $autoDriveCleanup && $hasDrive, // handle Drive backup synchronously right below so we can auto-purge immediately
        );

        $sizeBytes = (int) $asset->size_bytes;
        $driveFileId = $asset->drive_file_id;
        $driveWebUrl = $asset->drive_web_url;
        $purgedAt = null;

        if ($autoDriveCleanup && $hasDrive) {
            $report(94, 'Mengunggah hasil MP4 ke Google Drive Anda (Chunked Streaming)...');
            $backedUp = $this->driveArchive->backupAsset($asset);
            $asset->refresh();

            if ($backedUp && ! empty($asset->drive_file_id)) {
                $driveFileId = $asset->drive_file_id;
                $driveWebUrl = $asset->drive_web_url;

                $report(98, 'Upload Drive sukses! Membersihkan file besar di disk VPS...');
                $disk = Storage::disk($asset->disk);
                if ($disk->exists($asset->path)) {
                    $disk->delete($asset->path);
                }

                DB::transaction(function () use ($asset, $user, $sizeBytes, &$purgedAt): void {
                    $purgedAt = now();
                    $asset->forceFill(['purged_from_vps_at' => $purgedAt])->save();

                    /** @var User|null $locked */
                    $locked = User::query()->whereKey($user->id)->lockForUpdate()->first();
                    if ($locked !== null && $sizeBytes > 0) {
                        $locked->storage_used_bytes = max(0, $locked->storage_used_bytes - $sizeBytes);
                        $locked->save();
                    }
                });
            }
        }

        $job->forceFill([
            'status' => 'completed',
            'progress' => 100,
            'stage_message' => $purgedAt !== null
                ? 'Selesai! Tersimpan aman di Google Drive & file sementara VPS sudah dibersihkan.'
                : 'Selesai! Video MP4 siap diunduh.',
            'output_asset_id' => $asset->id,
            'output_size_bytes' => $sizeBytes,
            'output_duration_seconds' => $targetSeconds,
            'drive_file_id' => $driveFileId,
            'drive_web_url' => $driveWebUrl,
            'auto_purged_from_vps_at' => $purgedAt,
            'completed_at' => now(),
            'error_message' => null,
        ])->save();

        return $job->fresh(['outputAsset']) ?? $job;
    }

    /**
     * @param  list<string>  $audioPaths
     * @param  array<string, mixed>  $cfg
     */
    private function buildBaseAudioCycle(string $ffmpeg, array $audioPaths, array $cfg, string $workDir): string
    {
        $joinedAudio = "{$workDir}/audio_joined.wav";
        $seamlessLoop = (bool) ($cfg['seamless_audio_loop'] ?? true);

        if ($seamlessLoop) {
            // 1) Normalize every track to stereo 44.1kHz WAV and strip dead silence / intro-outro fade tails
            $normPaths = [];
            $minDur = 9999.0;
            foreach ($audioPaths as $idx => $p) {
                $wav = "{$workDir}/norm_{$idx}.wav";
                $origDur = $this->probeDurationSeconds($ffmpeg, $p, 10.0);

                $trimProc = new Process([
                    $ffmpeg, '-y', '-i', $p,
                    '-af', 'silenceremove=start_periods=1:start_duration=0.04:start_threshold=-42dB,areverse,silenceremove=start_periods=1:start_duration=0.04:start_threshold=-42dB,areverse,aformat=sample_fmts=fltp:sample_rates=44100:channel_layouts=stereo',
                    '-ar', '44100', '-ac', '2', '-c:a', 'pcm_s16le',
                    $wav,
                ]);
                $trimProc->setTimeout(120);
                $trimProc->run();

                $trimmedDur = ($trimProc->isSuccessful() && is_file($wav))
                    ? $this->probeDurationSeconds($ffmpeg, $wav, 0.0)
                    : 0.0;

                // Keep fallback if track is ultra-quiet or very short (< 1.2s after trim)
                if (! $trimProc->isSuccessful() || $trimmedDur < min(1.2, $origDur * 0.5)) {
                    $fallbackNorm = new Process([
                        $ffmpeg, '-y', '-i', $p,
                        '-ar', '44100', '-ac', '2', '-c:a', 'pcm_s16le',
                        $wav,
                    ]);
                    $fallbackNorm->setTimeout(120);
                    $fallbackNorm->run();
                    if (! $fallbackNorm->isSuccessful() || ! is_file($wav)) {
                        throw new RuntimeException('Gagal menyiapkan salah satu track audio album.');
                    }
                    $trimmedDur = $this->probeDurationSeconds($ffmpeg, $wav, $origDur);
                }

                $minDur = min($minDur, max(0.5, $trimmedDur));
                $normPaths[] = $wav;
            }

            // 2) Crossfade ALL tracks sequentially in batches of <= 5 so even 30 tracks blend smoothly without silent gaps
            $crossfadeSec = min(2.5, max(0.15, round($minDur * 0.25, 2)));
            $stageIdx = 0;
            $currentBatch = $normPaths;

            while (count($currentBatch) > 1) {
                $nextBatch = [];
                foreach (array_chunk($currentBatch, 5) as $chunkIdx => $chunk) {
                    if (count($chunk) === 1) {
                        $nextBatch[] = $chunk[0];
                        continue;
                    }

                    $chunkOut = "{$workDir}/cf_s{$stageIdx}_c{$chunkIdx}.wav";
                    $inputs = [];
                    $filters = [];
                    foreach ($chunk as $i => $cp) {
                        $inputs[] = '-i';
                        $inputs[] = $cp;
                        $filters[] = "[{$i}:a]aformat=sample_fmts=fltp:sample_rates=44100:channel_layouts=stereo[a{$i}]";
                    }
                    $prev = '[a0]';
                    for ($i = 1; $i < count($chunk); $i++) {
                        $out = $i === count($chunk) - 1 ? '[aout]' : "[am{$i}]";
                        $filters[] = sprintf('%s[a%d]acrossfade=d=%.2f:c1=qsin:c2=qsin%s', $prev, $i, $crossfadeSec, $out);
                        $prev = $out;
                    }
                    $proc = new Process(array_merge(
                        [$ffmpeg, '-y'],
                        $inputs,
                        ['-filter_complex', implode(';', $filters), '-map', '[aout]', '-ar', '44100', '-ac', '2', '-c:a', 'pcm_s16le', $chunkOut],
                    ));
                    $proc->setTimeout(360);
                    $proc->run();
                    if (! $proc->isSuccessful() || ! is_file($chunkOut)) {
                        throw new RuntimeException('Gagal menggabungkan playlist audio dengan crossfade: '.trim($proc->getErrorOutput()));
                    }
                    $nextBatch[] = $chunkOut;
                }
                $currentBatch = $nextBatch;
                $stageIdx++;
            }

            $mergedWav = $currentBatch[0];
            $mergedDur = $this->probeDurationSeconds($ffmpeg, $mergedWav, 10.0);

            // 3) Wrap-around Loop Seam: crossfade the end tail directly into the opening head so looping back to 0 has zero dip/outro
            $seamDur = $mergedDur >= 14.0 ? 2.5 : ($mergedDur >= 3.5 ? 0.6 : 0.0);
            if ($seamDur > 0.0 && $mergedDur > ($seamDur * 2.5)) {
                $bodyEnd = $mergedDur - $seamDur;
                $seamGraph = sprintf(
                    '[0:a]asplit=3[a1][a2][a3];'
                    .'[a1]atrim=start=0:duration=%.3f,asetpts=PTS-STARTPTS,afade=t=in:st=0:d=%.3f:curve=qsin[h_in];'
                    .'[a2]atrim=start=%.3f:end=%.3f,asetpts=PTS-STARTPTS[body];'
                    .'[a3]atrim=start=%.3f:duration=%.3f,asetpts=PTS-STARTPTS,afade=t=out:st=0:d=%.3f:curve=qsin[t_out];'
                    .'[t_out][h_in]amix=inputs=2:duration=first:normalize=0[seam];'
                    .'[body][seam]concat=n=2:v=0:a=1[aout]',
                    $seamDur,
                    $seamDur,
                    $seamDur,
                    $bodyEnd,
                    $bodyEnd,
                    $seamDur,
                    $seamDur,
                );
                $seamProc = new Process([
                    $ffmpeg, '-y', '-i', $mergedWav,
                    '-filter_complex', $seamGraph,
                    '-map', '[aout]',
                    '-ar', '44100', '-ac', '2', '-c:a', 'pcm_s16le',
                    $joinedAudio,
                ]);
                $seamProc->setTimeout(240);
                $seamProc->run();
                if (! $seamProc->isSuccessful() || ! is_file($joinedAudio)) {
                    @copy($mergedWav, $joinedAudio);
                }
            } else {
                @copy($mergedWav, $joinedAudio);
            }
        } elseif (count($audioPaths) === 1) {
            $dur = max(3.0, $this->probeDurationSeconds($ffmpeg, $audioPaths[0], 30.0));
            $fadeOutStart = max(0.5, $dur - 1.5);
            $proc = new Process([
                $ffmpeg, '-y', '-i', $audioPaths[0],
                '-af', sprintf('afade=t=in:st=0:d=1.0,afade=t=out:st=%.2f:d=1.5', $fadeOutStart),
                '-ar', '44100', '-ac', '2', '-c:a', 'pcm_s16le',
                $joinedAudio,
            ]);
            $proc->setTimeout(240);
            $proc->run();
            if (! $proc->isSuccessful() || ! is_file($joinedAudio)) {
                throw new RuntimeException('Gagal memproses audio utama: '.trim($proc->getErrorOutput()));
            }
        } else {
            // Standard playlist mode with intro/outro preserved
            $listFile = "{$workDir}/audio_concat.txt";
            $lines = '';
            foreach ($audioPaths as $idx => $p) {
                $wav = "{$workDir}/part_{$idx}.wav";
                $normP = new Process([$ffmpeg, '-y', '-i', $p, '-ar', '44100', '-ac', '2', '-c:a', 'pcm_s16le', $wav]);
                $normP->setTimeout(120);
                $normP->run();
                if (! $normP->isSuccessful()) {
                    throw new RuntimeException('Gagal menyiapkan salah satu track audio album.');
                }
                $esc = str_replace("'", "'\\''", str_replace('\\', '/', $wav));
                $lines .= "file '{$esc}'\n";
            }
            file_put_contents($listFile, $lines);
            $proc = new Process([$ffmpeg, '-y', '-f', 'concat', '-safe', '0', '-i', $listFile, '-c', 'copy', $joinedAudio]);
            $proc->setTimeout(360);
            $proc->run();
            if (! $proc->isSuccessful() || ! is_file($joinedAudio)) {
                throw new RuntimeException('Gagal menggabungkan playlist audio: '.trim($proc->getErrorOutput()));
            }
        }

        $joinedDur = max(3.0, $this->probeDurationSeconds($ffmpeg, $joinedAudio, 30.0));
        $ambience = (string) ($cfg['ambience'] ?? 'none');
        $ambienceVol = max(0.05, min(0.50, ((int) ($cfg['ambience_volume'] ?? 18)) / 100));
        $antiClaim = (bool) ($cfg['anti_claim'] ?? false);

        $finalAudioCycle = "{$workDir}/audio_cycle.m4a";
        $mainChain = '[0:a]aformat=sample_fmts=fltp:sample_rates=44100:channel_layouts=stereo';
        if ($antiClaim) {
            $mainChain .= ',asetrate=44100*1.015,aresample=44100,atempo=1.01';
        }

        $ambienceFilter = $this->ambienceAudioFilter($ambience, $joinedDur);
        if ($ambienceFilter !== null) {
            $filterComplex = "{$mainChain}[main];{$ambienceFilter}[amb];[main][amb]amix=inputs=2:duration=first:weights=1 "
                .sprintf('%.2f', $ambienceVol)
                .',loudnorm=I=-15:TP=-1.5:LRA=11[aout]';
            $args = [
                $ffmpeg, '-y', '-i', $joinedAudio,
                '-filter_complex', $filterComplex,
                '-map', '[aout]',
                '-c:a', 'aac', '-b:a', '128k', '-ar', '44100', '-ac', '2',
                $finalAudioCycle,
            ];
        } else {
            $args = [
                $ffmpeg, '-y', '-i', $joinedAudio,
                '-filter_complex', "{$mainChain},loudnorm=I=-15:TP=-1.5:LRA=11[aout]",
                '-map', '[aout]',
                '-c:a', 'aac', '-b:a', '128k', '-ar', '44100', '-ac', '2',
                $finalAudioCycle,
            ];
        }

        $proc = new Process($args);
        $proc->setTimeout(360);
        $proc->run();

        // Fallback without loudnorm if digital silence triggers filter edge cases
        if (! $proc->isSuccessful() || ! is_file($finalAudioCycle)) {
            $fallbackProc = new Process([
                $ffmpeg, '-y', '-i', $joinedAudio,
                '-c:a', 'aac', '-b:a', '128k', '-ar', '44100', '-ac', '2',
                $finalAudioCycle,
            ]);
            $fallbackProc->setTimeout(240);
            $fallbackProc->run();
            if (! $fallbackProc->isSuccessful() || ! is_file($finalAudioCycle)) {
                throw new RuntimeException('Gagal mengompres siklus audio AAC: '.trim($proc->getErrorOutput()));
            }
        }

        return $finalMp4Audio = $finalAudioCycle;
    }

    private function ambienceAudioFilter(string $ambience, float $durationSec): ?string
    {
        $dur = sprintf('%.2f', $durationSec);

        return match ($ambience) {
            'rain' => "anoisesrc=color=pink:sample_rate=44100:duration={$dur},highpass=f=320,lowpass=f=3800,volume=0.55",
            'ocean' => "anoisesrc=color=brown:sample_rate=44100:duration={$dur},lowpass=f=900,tremolo=f=0.14:d=0.65,volume=0.85",
            'fireplace' => "anoisesrc=color=brown:sample_rate=44100:duration={$dur},bandpass=f=750:width_type=h:w=900,tremolo=f=3.2:d=0.45,volume=0.75",
            'night' => "anoisesrc=color=pink:sample_rate=44100:duration={$dur},lowpass=f=1200,highpass=f=120,aecho=0.8:0.88:60:0.4,volume=0.45",
            default => null,
        };
    }

    private function prepareVisualBaseClip(
        string $ffmpeg,
        string $localVisual,
        bool $isImage,
        string $loopMode,
        int $width,
        int $height,
        string $profile,
        string $workDir,
    ): string {
        $out = "{$workDir}/visual_base.mp4";
        $crf = $profile === 'sharp_1080p' ? '25' : '27';

        if ($loopMode === 'random') {
            $pool = ['boomerang', 'zoom_out', 'pan_lr', 'pan_ud', 'cinematic_float', 'pulse_glow'];
            $loopMode = $pool[array_rand($pool)];
        }

        if ($isImage) {
            if ($loopMode === 'static') {
                // Rock-solid locked static frame: ideal when dragged elements sit over lanterns, cups, or fireplaces
                $vf = sprintf(
                    'scale=%d:%d:force_original_aspect_ratio=increase,crop=%d:%d,setsar=1,fps=24,format=yuv420p',
                    $width,
                    $height,
                    $width,
                    $height,
                );
                $proc = new Process([
                    $ffmpeg, '-y', '-loop', '1', '-t', '2', '-i', $localVisual,
                    '-vf', $vf,
                    '-t', '2',
                    '-c:v', 'libx264', '-preset', 'veryfast', '-crf', $crf, '-r', '24', '-g', '48', '-sc_threshold', '0',
                    '-an', $out,
                ]);
            } else {
                $zoomExpr = match ($loopMode) {
                    'forward' => '1.0+0.08*(on/239)',
                    'zoom_out' => '1.08-0.08*(on/239)',
                    'pan_lr', 'pan_ud' => '1.08',
                    'cinematic_float' => '1.05+0.03*sin(2*PI*on/239)',
                    'pulse_glow' => '1.0+0.04*0.5*(1-cos(2*PI*on/239))',
                    default => '1.0+0.07*0.5*(1-cos(2*PI*on/239))',
                };
                $xExpr = match ($loopMode) {
                    'pan_lr' => '(iw-iw/zoom)*0.5*(1-cos(2*PI*on/239))',
                    'cinematic_float' => '(iw-iw/zoom)*(0.5+0.42*sin(2*PI*on/239))',
                    default => 'iw/2-(iw/zoom/2)',
                };
                $yExpr = match ($loopMode) {
                    'pan_ud' => '(ih-ih/zoom)*0.5*(1-cos(2*PI*on/239))',
                    'cinematic_float' => '(ih-ih/zoom)*(0.5+0.42*cos(2*PI*on/239))',
                    default => 'ih/2-(ih/zoom/2)',
                };

                $extraFilter = $loopMode === 'pulse_glow'
                    ? ',eq=brightness=\'0.035*sin(2*PI*t/10)\':eval=frame'
                    : '';

                $vf = sprintf(
                    'scale=%d:%d:force_original_aspect_ratio=increase,crop=%d:%d,setsar=1,zoompan=z=\'%s\':x=\'%s\':y=\'%s\':d=240:s=%dx%d:fps=24%s,format=yuv420p',
                    $width * 4,
                    $height * 4,
                    $width * 4,
                    $height * 4,
                    $zoomExpr,
                    $xExpr,
                    $yExpr,
                    $width,
                    $height,
                    $extraFilter,
                );
                $proc = new Process([
                    $ffmpeg, '-y', '-i', $localVisual,
                    '-vf', $vf,
                    '-t', '10',
                    '-c:v', 'libx264', '-preset', 'veryfast', '-crf', $crf, '-r', '24', '-g', '48', '-sc_threshold', '0',
                    '-an', $out,
                ]);
            }
        } elseif ($loopMode === 'static') {
            $vf = sprintf('fps=24,scale=%d:%d:force_original_aspect_ratio=increase,crop=%d:%d,setsar=1,format=yuv420p', $width, $height, $width, $height);
            $proc = new Process([
                $ffmpeg, '-y', '-i', $localVisual,
                '-vf', $vf,
                '-frames:v', '1',
                '-f', 'image2', '-vcodec', 'png', "{$workDir}/still_frame.png",
            ]);
            $proc->setTimeout(60);
            $proc->run();
            if ($proc->isSuccessful() && is_file("{$workDir}/still_frame.png")) {
                $proc = new Process([
                    $ffmpeg, '-y', '-loop', '1', '-t', '2', '-i', "{$workDir}/still_frame.png",
                    '-t', '2', '-vf', 'fps=24,format=yuv420p',
                    '-c:v', 'libx264', '-preset', 'veryfast', '-crf', $crf, '-r', '24', '-g', '48', '-sc_threshold', '0',
                    '-an', $out,
                ]);
            }
        } elseif ($loopMode === 'boomerang') {
            $srcDur = $this->probeDurationSeconds($ffmpeg, $localVisual, 6.0);
            $clipDur = min(10.0, max(2.0, $srcDur));
            $fc = sprintf(
                '[0:v]trim=duration=%.2f,setpts=PTS-STARTPTS,fps=24,scale=%d:%d:force_original_aspect_ratio=increase,crop=%d:%d,setsar=1,format=yuv420p,split=2[vf][vr];[vr]reverse,setpts=PTS-STARTPTS[vrev];[vf][vrev]concat=n=2:v=1:a=0[vout]',
                $clipDur,
                $width,
                $height,
                $width,
                $height,
            );
            $proc = new Process([
                $ffmpeg, '-y', '-i', $localVisual,
                '-filter_complex', $fc,
                '-map', '[vout]',
                '-c:v', 'libx264', '-preset', 'veryfast', '-crf', $crf, '-r', '24', '-g', '48', '-sc_threshold', '0',
                '-an', $out,
            ]);
        } else {
            $vf = sprintf('fps=24,scale=%d:%d:force_original_aspect_ratio=increase,crop=%d:%d,setsar=1,format=yuv420p', $width, $height, $width, $height);
            $proc = new Process([
                $ffmpeg, '-y', '-i', $localVisual,
                '-vf', $vf,
                '-c:v', 'libx264', '-preset', 'veryfast', '-crf', $crf, '-r', '24', '-g', '48', '-sc_threshold', '0',
                '-an', $out,
            ]);
        }

        $proc->setTimeout(240);
        $proc->run();
        if (! $proc->isSuccessful() || ! is_file($out)) {
            throw new RuntimeException('Gagal menyiapkan klip dasar visual: '.trim($proc->getErrorOutput()));
        }

        return $out;
    }

    /**
     * Raw video stream-copy path (no pixel re-encoding) when no overlays/logo/visualizer are selected.
     */
    private function buildRawVisualStreamCycle(
        string $ffmpeg,
        string $localVisual,
        string $audioCyclePath,
        float $cycleSec,
        string $outPath,
        string $workDir,
    ): void {
        $vDur = max(1.0, $this->probeDurationSeconds($ffmpeg, $localVisual, 5.0));
        $repeats = max(1, (int) ceil(($cycleSec + 1.0) / $vDur));

        $list = '';
        $esc = str_replace("'", "'\\''", str_replace('\\', '/', $localVisual));
        for ($i = 0; $i < $repeats; $i++) {
            $list .= "file '{$esc}'\n";
        }
        $listFile = "{$workDir}/raw_v_concat.txt";
        file_put_contents($listFile, $list);

        $stretchedVisual = "{$workDir}/raw_v_cycle.mp4";
        $p1 = new Process([
            $ffmpeg, '-y', '-f', 'concat', '-safe', '0', '-i', $listFile,
            '-t', sprintf('%.2f', $cycleSec),
            '-an', '-c:v', 'copy',
            $stretchedVisual,
        ]);
        $p1->setTimeout(180);
        $p1->run();

        if (! $p1->isSuccessful() || ! is_file($stretchedVisual)) {
            // Fallback cleanly if container doesn't permit raw concat copy
            $visualBase = $this->prepareVisualBaseClip($ffmpeg, $localVisual, false, 'forward', 1280, 720, 'compact_720p', $workDir);
            $this->composeSingleCycleWithOverlays($ffmpeg, $visualBase, $audioCyclePath, $cycleSec, 1280, 720, 'compact_720p', [], null, null, [], $outPath, $workDir);

            return;
        }

        $p2 = new Process([
            $ffmpeg, '-y',
            '-i', $stretchedVisual,
            '-i', $audioCyclePath,
            '-map', '0:v:0', '-map', '1:a:0',
            '-c:v', 'copy', '-c:a', 'copy',
            '-shortest', '-movflags', '+faststart',
            $outPath,
        ]);
        $p2->setTimeout(180);
        $p2->run();

        if (! $p2->isSuccessful() || ! is_file($outPath)) {
            throw new RuntimeException('Gagal menggabungkan Stream-Copy video asli & audio: '.trim($p2->getErrorOutput()));
        }
    }

    /**
     * @param  list<string>  $builtInOverlays
     * @param  list<array<string, mixed>>  $elementLayers
     * @param  array<string, mixed>  $cfg
     */
    private function composeSingleCycleWithOverlays(
        string $ffmpeg,
        string $visualBasePath,
        string $audioCyclePath,
        float $cycleDurationSec,
        int $width,
        int $height,
        string $profile,
        array $builtInOverlays,
        ?Asset $customOverlayAsset,
        ?Asset $logoAsset,
        array $cfg,
        string $outPath,
        string $workDir,
        array $elementLayers = [],
    ): void {
        $crf = $profile === 'sharp_1080p' ? '25' : '27';
        $cycleWindow = sprintf('%.2f', $cycleDurationSec + 0.5);
        $maxFrames = max(30, (int) ceil(($cycleDurationSec + 0.5) * 24));
        $visStyle = (string) ($cfg['visualizer_style'] ?? 'none');
        $hasVisualizer = in_array($visStyle, ['bars', 'wave', 'cline'], true);

        $inputs = [
            '-stream_loop', '-1', '-t', $cycleWindow, '-i', $visualBasePath, // input 0: visual loop (bounded)
        ];
        $nextIdx = 1;
        $filters = ['[0:v]fps=24,setsar=1,format=yuv420p[base0]'];
        $current = '[base0]';
        $step = 0;

        // 1) Built-in overlays (rain, smoke, clouds, stars, fireflies) — decoded ONCE via bounded loop filter
        $builtinOp = max(0.25, min(1.0, ((int) ($cfg['builtin_overlay_opacity'] ?? 75)) / 100));
        foreach ($builtInOverlays as $preset) {
            $tile = $this->overlayGenerator->ensureOverlayTile($preset, $width, $height);
            $inputs[] = '-i';
            $inputs[] = $tile['path'];
            $inIdx = $nextIdx++;
            $step++;

            $cropLabel = "[ovc{$step}]";
            $outLabel = "[base{$step}]";
            $filters[] = sprintf(
                '[%d:v]format=rgba,loop=loop=%d:size=1:start=0,fps=24,setpts=PTS-STARTPTS,crop=%s,scale=%d:%d:flags=fast_bilinear,colorchannelmixer=aa=%.2f%s;%s%soverlay=0:0:shortest=1:format=auto%s',
                $inIdx,
                $maxFrames,
                $tile['crop_expr'],
                $width,
                $height,
                $builtinOp,
                $cropLabel,
                $current,
                $cropLabel,
                $outLabel,
            );
            $current = $outLabel;
        }

        // 2) Custom uploaded overlay (Image PNG/JPG OR Video MP4/WebM)
        if ($customOverlayAsset !== null) {
            $localOv = $this->materializeAsset($customOverlayAsset, $workDir, 'custom_ov');
            $ovOp = max(0.10, min(1.0, ((int) ($cfg['custom_overlay_opacity'] ?? 65)) / 100));
            $ovPos = (string) ($cfg['custom_overlay_position'] ?? 'full');
            $ovScalePct = max(15, min(100, (int) ($cfg['custom_overlay_scale_pct'] ?? 100)));
            $ovBlend = (string) ($cfg['custom_overlay_blend'] ?? 'screen');

            if ($customOverlayAsset->kind === AssetKind::Video) {
                $inputs[] = '-stream_loop';
                $inputs[] = '-1';
                $inputs[] = '-t';
                $inputs[] = $cycleWindow;
                $inputs[] = '-i';
                $inputs[] = $localOv;
                $inIdx = $nextIdx++;
                $step++;

                $scaled = "[cov{$step}]";
                $outLabel = "[base{$step}]";
                if ($ovBlend === 'screen') {
                    $filters[] = sprintf(
                        '[%d:v]fps=24,scale=%d:%d:force_original_aspect_ratio=increase,crop=%d:%d,setsar=1,format=yuv420p%s;%s%sblend=all_mode=screen:all_opacity=%.2f:shortest=1%s',
                        $inIdx,
                        $width,
                        $height,
                        $width,
                        $height,
                        $scaled,
                        $current,
                        $scaled,
                        $ovOp,
                        $outLabel,
                    );
                } else {
                    $filters[] = sprintf(
                        '[%d:v]fps=24,scale=%d:%d:force_original_aspect_ratio=increase,crop=%d:%d,setsar=1,format=rgba,colorchannelmixer=aa=%.2f%s;%s%soverlay=0:0:shortest=1:format=auto%s',
                        $inIdx,
                        $width,
                        $height,
                        $width,
                        $height,
                        $ovOp,
                        $scaled,
                        $current,
                        $scaled,
                        $outLabel,
                    );
                }
                $current = $outLabel;
            } else {
                $inputs[] = '-i';
                $inputs[] = $localOv;
                $inIdx = $nextIdx++;
                $step++;

                $scaled = "[cov{$step}]";
                $outLabel = "[base{$step}]";
                $targetW = $ovPos === 'full' ? $width : max(80, (int) round($width * $ovScalePct / 100));
                $scaleFilter = $ovPos === 'full'
                    ? sprintf('scale=%d:%d:force_original_aspect_ratio=increase,crop=%d:%d', $width, $height, $width, $height)
                    : sprintf('scale=%d:-1', $targetW);
                $xy = $this->overlayXY($ovPos, 28);

                $filters[] = sprintf(
                    '[%d:v]format=rgba,%s,colorchannelmixer=aa=%.2f,loop=loop=%d:size=1:start=0,fps=24,setpts=PTS-STARTPTS%s;%s%soverlay=%s:shortest=1:format=auto%s',
                    $inIdx,
                    $scaleFilter,
                    $ovOp,
                    $maxFrames,
                    $scaled,
                    $current,
                    $scaled,
                    $xy,
                    $outLabel,
                );
                $current = $outLabel;
            }
        }

        // 2.5) Draggable Animated Element Layers (butterflies, steam, leaves, bokeh, candle, water shimmer, or custom GIF/PNG/Video)
        foreach ($elementLayers as $elIdx => $el) {
            $kind = (string) ($el['kind'] ?? 'preset');
            $xFrac = max(0.0, min(1.0, ((float) ($el['x_pct'] ?? 50)) / 100));
            $yFrac = max(0.0, min(1.0, ((float) ($el['y_pct'] ?? 50)) / 100));
            $scalePct = max(4.0, min(80.0, (float) ($el['scale_pct'] ?? 12)));
            $elOp = max(0.15, min(1.0, ((int) ($el['opacity'] ?? 90)) / 100));
            $speed = max(0.3, min(2.5, (float) ($el['speed'] ?? 1.0)));
            $targetW = max(24, (int) round($width * ($scalePct / 100)));

            if ($kind === 'preset') {
                $preset = (string) ($el['preset'] ?? '');
                $seq = $this->elementGenerator->ensureSequence($preset);
                $fpsVal = max(4, min(30, (int) round($seq['fps'] * $speed)));

                $inputs[] = '-stream_loop';
                $inputs[] = '-1';
                $inputs[] = '-f';
                $inputs[] = 'image2';
                $inputs[] = '-framerate';
                $inputs[] = (string) $fpsVal;
                $inputs[] = '-t';
                $inputs[] = $cycleWindow;
                $inputs[] = '-i';
                $inputs[] = $seq['pattern'];
                $inIdx = $nextIdx++;
                $step++;

                $outLabel = "[base{$step}]";
                $xExpr = sprintf('W*%.4f-w/2+sin(t*%.2f)*W*%.4f', $xFrac, $seq['hover_freq_x'] * $speed, $seq['hover_amp_x']);
                $yExpr = sprintf('H*%.4f-h/2+cos(t*%.2f)*H*%.4f', $yFrac, $seq['hover_freq_y'] * $speed, $seq['hover_amp_y']);

                $filters[] = sprintf(
                    '[%d:v]format=rgba,scale=%d:-1,colorchannelmixer=aa=%.2f,setpts=PTS-STARTPTS[el%d];%s[el%d]overlay=x=\'%s\':y=\'%s\':shortest=1:format=auto%s',
                    $inIdx,
                    $targetW,
                    $elOp,
                    $step,
                    $current,
                    $step,
                    $xExpr,
                    $yExpr,
                    $outLabel,
                );
                $current = $outLabel;
            } elseif ($kind === 'custom' && ($el['_asset'] ?? null) instanceof Asset) {
                /** @var Asset $elAsset */
                $elAsset = $el['_asset'];
                $localEl = $this->materializeAsset($elAsset, $workDir, "custom_el_{$elIdx}");
                $isAnimatedInput = $elAsset->kind === AssetKind::Video || str_contains(strtolower((string) $elAsset->mime), 'gif');
                $blend = (string) ($el['blend'] ?? 'normal');

                if ($isAnimatedInput) {
                    $inputs[] = '-stream_loop';
                    $inputs[] = '-1';
                    $inputs[] = '-t';
                    $inputs[] = $cycleWindow;
                    $inputs[] = '-i';
                    $inputs[] = $localEl;
                } else {
                    $inputs[] = '-i';
                    $inputs[] = $localEl;
                }
                $inIdx = $nextIdx++;
                $step++;

                $outLabel = "[base{$step}]";
                $keyFilter = $blend === 'screen' ? 'colorkey=0x000000:0.18:0.18,' : '';
                $loopFilter = $isAnimatedInput
                    ? 'fps=24,setpts=PTS-STARTPTS'
                    : sprintf('loop=loop=%d:size=1:start=0,fps=24,setpts=PTS-STARTPTS', $maxFrames);
                $xExpr = sprintf('W*%.4f-w/2', $xFrac);
                $yExpr = sprintf('H*%.4f-h/2', $yFrac);

                $filters[] = sprintf(
                    '[%d:v]format=rgba,%sscale=%d:-1,colorchannelmixer=aa=%.2f,%s[el%d];%s[el%d]overlay=x=\'%s\':y=\'%s\':shortest=1:format=auto%s',
                    $inIdx,
                    $keyFilter,
                    $targetW,
                    $elOp,
                    $loopFilter,
                    $step,
                    $current,
                    $step,
                    $xExpr,
                    $yExpr,
                    $outLabel,
                );
                $current = $outLabel;
            }
        }

        // 3) Logo Channel Overlay (decoded & scaled ONCE, then repeated cleanly)
        if ($logoAsset !== null) {
            $localLogo = $this->materializeAsset($logoAsset, $workDir, 'logo_ov');
            $inputs[] = '-i';
            $inputs[] = $localLogo;
            $inIdx = $nextIdx++;
            $step++;

            $logoScale = max(5, min(35, (int) ($cfg['logo_scale_pct'] ?? 12)));
            $logoOp = max(0.15, min(1.0, ((int) ($cfg['logo_opacity'] ?? 90)) / 100));
            $logoPos = (string) ($cfg['logo_position'] ?? 'tr');
            $logoW = max(48, (int) round($width * $logoScale / 100));
            $xy = $this->overlayXY($logoPos, 28);

            $outLabel = "[base{$step}]";
            $filters[] = sprintf(
                '[%d:v]format=rgba,scale=%d:-1,colorchannelmixer=aa=%.2f,loop=loop=%d:size=1:start=0,fps=24,setpts=PTS-STARTPTS[lg%d];%s[lg%d]overlay=%s:shortest=1:format=auto%s',
                $inIdx,
                $logoW,
                $logoOp,
                $maxFrames,
                $step,
                $current,
                $step,
                $xy,
                $outLabel,
            );
            $current = $outLabel;
        }

        $filters[] = "{$current}format=yuv420p[vfinal]";

        $preVisPath = $hasVisualizer ? "{$workDir}/base_previs.mp4" : $outPath;
        $pass1Args = [$ffmpeg, '-y', '-threads', '2', '-filter_complex_threads', '1'];
        foreach ($inputs as $arg) {
            $pass1Args[] = $arg;
        }
        if (! $hasVisualizer) {
            $pass1Args[] = '-i';
            $pass1Args[] = $audioCyclePath;
            $audioIdx = $nextIdx;
        } else {
            $audioIdx = -1;
        }

        $pass1Args = array_merge($pass1Args, [
            '-filter_complex', implode(';', $filters),
            '-map', '[vfinal]',
        ]);
        if (! $hasVisualizer) {
            $pass1Args[] = '-map';
            $pass1Args[] = "{$audioIdx}:a:0";
            $pass1Args[] = '-c:a';
            $pass1Args[] = 'copy';
        } else {
            $pass1Args[] = '-an';
        }
        $pass1Args = array_merge($pass1Args, [
            '-t', sprintf('%.2f', $cycleDurationSec),
            '-c:v', 'libx264',
            '-preset', 'veryfast',
            '-crf', $crf,
            '-r', '24',
            '-g', '48',
            '-sc_threshold', '0',
            '-shortest',
            '-movflags', '+faststart',
            $preVisPath,
        ]);

        $proc = new Process($pass1Args);
        $proc->setTimeout(900);
        $proc->run();

        if (! $proc->isSuccessful() || ! is_file($preVisPath)) {
            throw new RuntimeException('Gagal merender 1 siklus dasar dengan overlay: '.trim($proc->getErrorOutput()));
        }

        // 4) Optional FFmpeg Audio Spectrum / Wave Visualizer in a dedicated clean 2-input pass
        if ($hasVisualizer) {
            $visW = max(320, ((int) round(($width * 0.72) / 2)) * 2);
            $visH = max(72, ((int) round(($height * 0.16) / 2)) * 2);
            $visColor = $this->sanitizeHexColor((string) ($cfg['visualizer_color'] ?? '#fbbf24'));
            $visPos = (string) ($cfg['visualizer_position'] ?? 'bc');
            $visOp = max(0.25, min(1.0, ((int) ($cfg['visualizer_opacity'] ?? 85)) / 100));
            $targetFrames = max(24, (int) floor($cycleDurationSec * 24));
            $visXY = match ($visPos) {
                'c' => '(W-w)/2:(H-h)/2',
                'tc' => '(W-w)/2:36',
                default => '(W-w)/2:H-h-36',
            };

            $visInputs = [
                '-i', $preVisPath,
                '-i', $audioCyclePath,
            ];

            $useSpacedBars = in_array($visStyle, ['bars', 'cline'], true) && extension_loaded('gd');
            if ($useSpacedBars) {
                $barCount = $visStyle === 'bars' ? 40 : 48;
                $barWidthRatio = $visStyle === 'bars' ? 0.62 : 0.55;
                $maskPath = "{$workDir}/vis_bar_mask_{$barCount}.png";
                $this->createVisualizerBarMask($maskPath, $visW, $visH, $barCount, $barWidthRatio);

                $visInputs = array_merge($visInputs, [
                    '-loop', '1', '-framerate', '24', '-t', $cycleWindow, '-i', $maskPath,
                ]);

                // Mix down to mono before showfreqs/showwaves so FFmpeg never paints channel-2 white over the gold bars,
                // then stretch discrete columns cleanly with nearest-neighbor and apply vertical bar gaps via alphamerge.
                $rawSpec = $visStyle === 'bars'
                    ? sprintf('[1:a]aformat=channel_layouts=mono,apad=pad_dur=3,showfreqs=s=%dx%d:mode=bar:fscale=log:ascale=cbrt:averaging=4:colors=0x%s:win_size=2048,fps=24,scale=%d:%d:flags=neighbor,format=rgba[vbar]', $barCount, $visH, $visColor, $visW, $visH)
                    : sprintf('[1:a]aformat=channel_layouts=mono,apad=pad_dur=3,showwaves=s=%dx%d:mode=cline:rate=24:scale=sqrt:colors=0x%s,scale=%d:%d:flags=neighbor,format=rgba[vbar]', $barCount, $visH, $visColor, $visW, $visH);

                $visGraph = sprintf(
                    '[0:v]format=yuv420p[v0];%s;[vbar]split[vrgb][valpha];[valpha]alphaextract[va];[2:v]format=gray,fps=24[vmask];[va][vmask]blend=all_mode=multiply:shortest=1[va2];[vrgb][va2]alphamerge,colorchannelmixer=aa=%.2f[vis];[v0][vis]overlay=%s:eof_action=repeat:format=auto,format=yuv420p[vout]',
                    $rawSpec,
                    $visOp,
                    $visXY,
                );
            } else {
                // Mono waveform/fallback: prevents channel-2 white bleed + apad/frames:v avoids FFmpeg 6.1 EOF OOM
                $visFilter = match ($visStyle) {
                    'bars' => sprintf('[1:a]aformat=channel_layouts=mono,apad=pad_dur=3,showfreqs=s=%dx%d:mode=bar:fscale=log:ascale=cbrt:averaging=4:colors=0x%s:win_size=2048,fps=24,format=rgba,colorchannelmixer=aa=%.2f[vis]', $visW, $visH, $visColor, $visOp),
                    'wave' => sprintf('[1:a]aformat=channel_layouts=mono,apad=pad_dur=3,showwaves=s=%dx%d:mode=p2p:rate=24:colors=0x%s,format=rgba,colorchannelmixer=aa=%.2f[vis]', $visW, $visH, $visColor, $visOp),
                    default => sprintf('[1:a]aformat=channel_layouts=mono,apad=pad_dur=3,showwaves=s=%dx%d:mode=cline:rate=24:colors=0x%s,format=rgba,colorchannelmixer=aa=%.2f[vis]', $visW, $visH, $visColor, $visOp),
                };
                $visGraph = sprintf('[0:v]format=yuv420p[v0];%s;[v0][vis]overlay=%s:eof_action=repeat:format=auto,format=yuv420p[vout]', $visFilter, $visXY);
            }

            $visArgs = array_merge([$ffmpeg, '-y', '-threads', '2', '-filter_complex_threads', '1'], $visInputs, [
                '-filter_complex', $visGraph,
                '-map', '[vout]',
                '-map', '1:a:0',
                '-frames:v', (string) $targetFrames,
                '-t', sprintf('%.2f', $cycleDurationSec),
                '-c:v', 'libx264',
                '-preset', 'veryfast',
                '-crf', $crf,
                '-r', '24',
                '-g', '48',
                '-sc_threshold', '0',
                '-c:a', 'copy',
                '-movflags', '+faststart',
                $outPath,
            ]);

            $visProc = new Process($visArgs);
            $visProc->setTimeout(600);
            $visProc->run();

            if (! $visProc->isSuccessful() || ! is_file($outPath)) {
                throw new RuntimeException('Gagal menambahkan visualizer spektrum audio: '.trim($visProc->getErrorOutput()));
            }
        }
    }

    private function createVisualizerBarMask(string $outPath, int $width, int $height, int $barCount, float $barWidthRatio): void
    {
        $img = imagecreatetruecolor($width, $height);
        if ($img === false) {
            throw new RuntimeException('Gagal membuat mask bar visualizer.');
        }

        $black = (int) imagecolorallocate($img, 0, 0, 0);
        $white = (int) imagecolorallocate($img, 255, 255, 255);
        imagefill($img, 0, 0, $black);

        $step = $width / max(1, $barCount);
        $barW = max(2, (int) round($step * $barWidthRatio));

        for ($i = 0; $i < $barCount; $i++) {
            $x1 = (int) round($i * $step + ($step - $barW) / 2);
            $x2 = min($width - 1, $x1 + $barW - 1);
            if ($x2 >= $x1) {
                imagefilledrectangle($img, $x1, 0, $x2, $height - 1, $white);
            }
        }

        imagepng($img, $outPath, 6);
        imagedestroy($img);
    }

    private function concatStreamCopyToTargetDuration(
        string $ffmpeg,
        string $cycleMp4,
        float $cycleSec,
        int $targetSeconds,
        string $outPath,
        string $workDir,
    ): void {
        $repeats = max(1, (int) ceil(($targetSeconds + 1.0) / max(1.0, $cycleSec)));
        $listTxt = "{$workDir}/loop_concat.txt";
        $esc = str_replace("'", "'\\''", str_replace('\\', '/', $cycleMp4));

        $fh = fopen($listTxt, 'wb');
        if ($fh === false) {
            throw new RuntimeException('Gagal menulis daftar concat FFmpeg.');
        }
        try {
            $line = "file '{$esc}'\n";
            for ($i = 0; $i < $repeats; $i++) {
                fwrite($fh, $line);
            }
        } finally {
            fclose($fh);
        }

        $proc = new Process([
            $ffmpeg, '-y',
            '-f', 'concat', '-safe', '0',
            '-i', $listTxt,
            '-t', (string) $targetSeconds,
            '-c', 'copy',
            '-movflags', '+faststart',
            $outPath,
        ]);
        $proc->setTimeout(600);
        $proc->run();

        if (! $proc->isSuccessful() || ! is_file($outPath)) {
            throw new RuntimeException('FFmpeg Stream-Copy gagal menggandakan video ke durasi target: '.trim($proc->getErrorOutput()));
        }
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function dimensionsFor(string $aspect, string $profile): array
    {
        $is1080 = $profile === 'sharp_1080p';

        return match ($aspect) {
            '9:16' => $is1080 ? [1080, 1920] : [720, 1280],
            '1:1' => $is1080 ? [1080, 1080] : [720, 720],
            default => $is1080 ? [1920, 1080] : [1280, 720],
        };
    }

    private function overlayXY(string $position, int $pad): string
    {
        return match ($position) {
            'tl' => "{$pad}:{$pad}",
            'bl' => "{$pad}:H-h-{$pad}",
            'br' => "W-w-{$pad}:H-h-{$pad}",
            'tc' => "(W-w)/2:{$pad}",
            'bc' => "(W-w)/2:H-h-{$pad}",
            'c' => '(W-w)/2:(H-h)/2',
            'full' => '0:0',
            default => "W-w-{$pad}:{$pad}", // tr
        };
    }

    private function sanitizeHexColor(string $hex): string
    {
        $clean = ltrim(trim($hex), '#');

        return preg_match('/^[0-9a-fA-F]{6}$/', $clean) === 1 ? strtolower($clean) : 'fbbf24';
    }

    private function materializeAsset(Asset $asset, string $workDir, string $prefix): string
    {
        $disk = Storage::disk($asset->disk);
        if (! $disk->exists($asset->path) && ! empty($asset->drive_file_id)) {
            $this->driveArchive->restoreAssetFromDrive($asset);
            $asset->refresh();
        }
        if (! $disk->exists($asset->path)) {
            throw new RuntimeException("Berkas asset {$prefix} tidak ditemukan di disk.");
        }

        $ext = pathinfo($asset->path, PATHINFO_EXTENSION) ?: 'bin';
        $localPath = "{$workDir}/{$prefix}.{$ext}";
        $read = $disk->readStream($asset->path);
        if (! is_resource($read)) {
            throw new RuntimeException("Gagal membaca stream asset {$prefix}.");
        }
        $write = fopen($localPath, 'wb');
        if ($write === false) {
            fclose($read);
            throw new RuntimeException("Gagal menulis berkas kerja {$prefix}.");
        }

        try {
            stream_copy_to_stream($read, $write);
        } finally {
            fclose($read);
            fclose($write);
        }

        return $localPath;
    }

    private function probeDurationSeconds(string $ffmpeg, string $filePath, float $fallback = 10.0): float
    {
        $info = $this->probeStreamInfo($ffmpeg, $filePath, $fallback);

        return $info['duration_sec'];
    }

    /**
     * @return array{duration_sec: float, width: int, height: int, video_codec: string}
     */
    private function probeStreamInfo(string $ffmpeg, string $filePath, float $fallbackDuration = 10.0): array
    {
        $ffprobe = preg_match('/ffmpeg(\.exe)?$/i', $ffmpeg) === 1
            ? (string) preg_replace('/ffmpeg(\.exe)?$/i', 'ffprobe$1', $ffmpeg)
            : 'ffprobe';
        $probe = new Process([
            $ffprobe, '-v', 'quiet', '-print_format', 'json', '-show_format', '-show_streams', $filePath,
        ]);
        $probe->setTimeout(20);
        $probe->run();

        if ($probe->isSuccessful()) {
            $decoded = json_decode($probe->getOutput(), true);
            if (is_array($decoded)) {
                $dur = (float) ($decoded['format']['duration'] ?? 0);
                $w = 0;
                $h = 0;
                $codec = '';
                foreach ((array) ($decoded['streams'] ?? []) as $st) {
                    if (($st['codec_type'] ?? '') === 'video') {
                        $w = (int) ($st['width'] ?? 0);
                        $h = (int) ($st['height'] ?? 0);
                        $codec = strtolower((string) ($st['codec_name'] ?? ''));
                        if ($dur <= 0 && ! empty($st['duration'])) {
                            $dur = (float) $st['duration'];
                        }
                        break;
                    }
                }

                if ($dur > 0) {
                    return [
                        'duration_sec' => $dur,
                        'width' => $w,
                        'height' => $h,
                        'video_codec' => $codec,
                    ];
                }
            }
        }

        // Fallback via ffmpeg -i stderr
        $proc = new Process([$ffmpeg, '-i', $filePath]);
        $proc->setTimeout(15);
        $proc->run();
        $err = $proc->getErrorOutput();
        $dur = $fallbackDuration;
        if (preg_match('/Duration:\s*(\d+):(\d+):(\d+(?:\.\d+)?)/', $err, $m) === 1) {
            $dur = ((int) $m[1] * 3600) + ((int) $m[2] * 60) + (float) $m[3];
        }

        return [
            'duration_sec' => max(1.0, $dur),
            'width' => 0,
            'height' => 0,
            'video_codec' => '',
        ];
    }
}
