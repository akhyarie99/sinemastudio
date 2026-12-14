<?php

declare(strict_types=1);

namespace App\Domain\Music\Album;

use App\Enums\AssetKind;
use App\Enums\AssetSource;
use App\Models\Asset;
use App\Models\MusicAlbum;
use App\Models\MusicAlbumTrack;
use App\Models\User;
use App\Services\Studio\AssetService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;

final class AlbumFfmpegRenderer
{
    public function __construct(
        private readonly AssetService $assetService,
    ) {
    }

    /**
     * Render 1 standalone track into an MP4 music video (combining Flow clips/Cloudflare images + MuGen audio).
     */
    public function renderSingleTrackVideo(User $user, MusicAlbum $album, MusicAlbumTrack $track): Asset
    {
        $track->loadMissing(['selectedMusicFile.asset', 'renderedClipAsset', 'generations.files.asset']);
        $audioAsset = $this->resolveTrackAudioAsset($track);
        if ($audioAsset === null) {
            throw new RuntimeException("Audio lagu untuk Track #{$track->position} ({$track->title}) belum siap.");
        }

        $ffmpeg = (string) config('studio.render.ffmpeg_bin', 'ffmpeg');
        [$width, $height] = $this->dimensionsForAspect($album->aspect_ratio ?: '16:9');
        $workDir = storage_path('app/private/tmp_album_'.Str::uuid());
        File::ensureDirectoryExists($workDir);

        try {
            $out = $this->renderTrackSegment($ffmpeg, $album, $track, $audioAsset, $workDir, $width, $height);
            $bytes = (string) file_get_contents($out['path']);

            $asset = $this->assetService->storeBytes(
                user: $user,
                bytes: $bytes,
                kind: AssetKind::Render,
                source: AssetSource::External,
                mime: 'video/mp4',
                extension: 'mp4',
                durationMs: max(1000, $out['duration_ms']),
                meta: [
                    'album_uuid' => $album->uuid,
                    'track_uuid' => $track->uuid,
                    'track_title' => $track->title,
                ],
            );

            $track->forceFill([
                'rendered_clip_asset_id' => $asset->id,
                'status' => 'mv_ready',
            ])->save();

            return $asset;
        } finally {
            File::deleteDirectory($workDir);
        }
    }

    /**
     * Compile all tracks of an album (sequentially) into 1 complete MP4 album + YouTube chapters.
     *
     * @param  array<string, mixed>  $options
     */
    public function compileAlbum(User $user, MusicAlbum $album, array $options = []): MusicAlbum
    {
        $album->load(['tracks.selectedMusicFile.asset', 'tracks.renderedClipAsset', 'tracks.generations.files.asset']);
        $tracks = $album->tracks;

        if ($tracks->isEmpty()) {
            throw new RuntimeException('Album belum memiliki daftar lagu.');
        }

        $readyPairs = [];
        foreach ($tracks as $track) {
            $audioAsset = $this->resolveTrackAudioAsset($track);
            if ($audioAsset !== null) {
                $readyPairs[] = ['track' => $track, 'audio' => $audioAsset];
            }
        }

        if ($readyPairs === []) {
            throw new RuntimeException('Minimal 1 track harus sudah memiliki audio MuGen selesai atau MP3 terunggah sebelum kompilasi album MP4.');
        }

        $ffmpeg = (string) config('studio.render.ffmpeg_bin', 'ffmpeg');
        [$width, $height] = $this->dimensionsForAspect($album->aspect_ratio ?: '16:9');
        $workDir = storage_path('app/private/tmp_album_full_'.Str::uuid());
        File::ensureDirectoryExists($workDir);

        $album->forceFill(['status' => 'compiling', 'error_message' => null])->save();

        try {
            $segmentFiles = [];
            $chapters = [];
            $cursorMs = 0;

            foreach ($readyPairs as $pair) {
                /** @var MusicAlbumTrack $t */
                $t = $pair['track'];
                /** @var Asset $audioAsset */
                $audioAsset = $pair['audio'];

                $seg = $this->renderTrackSegment($ffmpeg, $album, $t, $audioAsset, $workDir, $width, $height);
                $segmentFiles[] = $seg['path'];

                $chapters[] = [
                    'position' => $t->position,
                    'title' => $t->title,
                    'start_seconds' => (int) floor($cursorMs / 1000),
                    'timestamp' => $this->formatChapterTimestamp((int) floor($cursorMs / 1000)),
                    'duration_seconds' => (int) round($seg['duration_ms'] / 1000),
                ];

                $cursorMs += $seg['duration_ms'];
            }

            $finalMp4 = "{$workDir}/album_final.mp4";
            if (count($segmentFiles) === 1) {
                copy($segmentFiles[0], $finalMp4);
            } else {
                $concatLines = '';
                foreach ($segmentFiles as $sf) {
                    $escaped = str_replace("'", "'\\''", str_replace('\\', '/', $sf));
                    $concatLines .= "file '{$escaped}'\n";
                }
                $concatTxt = "{$workDir}/album_concat.txt";
                file_put_contents($concatTxt, $concatLines);

                $concatProc = new Process([
                    $ffmpeg,
                    '-y',
                    '-f', 'concat',
                    '-safe', '0',
                    '-i', $concatTxt,
                    '-c', 'copy',
                    '-movflags', '+faststart',
                    $finalMp4,
                ]);
                $concatProc->setTimeout(360);
                $concatProc->run();

                if (! $concatProc->isSuccessful() || ! is_file($finalMp4)) {
                    throw new RuntimeException('FFmpeg gagal menggabungkan track album: '.trim($concatProc->getErrorOutput()));
                }
            }

            $mp4Bytes = (string) file_get_contents($finalMp4);
            $compiledAsset = $this->assetService->storeBytes(
                user: $user,
                bytes: $mp4Bytes,
                kind: AssetKind::Render,
                source: AssetSource::External,
                mime: 'video/mp4',
                extension: 'mp4',
                durationMs: max(1000, $cursorMs),
                meta: [
                    'album_uuid' => $album->uuid,
                    'album_title' => $album->title,
                    'chapters_count' => count($chapters),
                ],
            );

            $album->forceFill([
                'compiled_asset_id' => $compiledAsset->id,
                'compiled_chapters' => $chapters,
                'status' => 'completed',
                'error_message' => null,
            ])->save();

            return $album->fresh(['compiledAsset', 'tracks.selectedMusicFile.asset', 'tracks.renderedClipAsset']);
        } catch (\Throwable $e) {
            $album->forceFill([
                'status' => 'ready',
                'error_message' => $e->getMessage(),
            ])->save();

            throw $e;
        } finally {
            File::deleteDirectory($workDir);
        }
    }

    public function resolveTrackAudioAsset(MusicAlbumTrack $track): ?Asset
    {
        if ($track->selectedMusicFile !== null && $track->selectedMusicFile->asset !== null) {
            return $track->selectedMusicFile->asset;
        }

        $completedGen = $track->generations->firstWhere('status', 'completed');
        if ($completedGen !== null) {
            $file = $completedGen->files->first(fn ($f): bool => $f->asset !== null);
            if ($file !== null && $file->asset !== null) {
                return $file->asset;
            }
        }

        return null;
    }

    /**
     * @return array{path: string, duration_ms: int}
     */
    private function renderTrackSegment(
        string $ffmpeg,
        MusicAlbum $album,
        MusicAlbumTrack $track,
        Asset $audioAsset,
        string $workDir,
        int $width,
        int $height,
    ): array {
        if (! Storage::disk($audioAsset->disk)->exists($audioAsset->path)) {
            throw new RuntimeException("Berkas audio Track #{$track->position} tidak ditemukan di penyimpanan.");
        }

        $audioBytes = (string) Storage::disk($audioAsset->disk)->get($audioAsset->path);
        $audioExt = str_contains($audioAsset->mime, 'wav') ? 'wav' : 'mp3';
        $audioPath = "{$workDir}/track_{$track->position}_audio.{$audioExt}";
        file_put_contents($audioPath, $audioBytes);

        $durationMs = $audioAsset->duration_ms && $audioAsset->duration_ms > 0
            ? (int) $audioAsset->duration_ms
            : $this->probeAudioDurationMs($audioPath, 15000);
        $durationSec = max(2.0, $durationMs / 1000.0);

        $outMp4 = "{$workDir}/track_{$track->position}_seg.mp4";
        $videoVisualPath = $this->prepareTrackVisualLoop($ffmpeg, $album, $track, $workDir, $width, $height, $durationSec);

        $loudnormTarget = (int) config('music.ffmpeg.loudnorm_target', -14);
        $fadeFilter = sprintf(
            'afade=t=in:st=0:d=0.4,afade=t=out:st=%.2f:d=0.8',
            max(0.4, $durationSec - 0.8),
        );
        $audioFilter = sprintf('loudnorm=I=%d:TP=-1.5:LRA=11,%s', $loudnormTarget, $fadeFilter);

        $runTrackFfmpeg = static function (string $filter) use ($ffmpeg, $videoVisualPath, $audioPath, $durationSec, $outMp4): Process {
            $p = new Process([
                $ffmpeg,
                '-y',
                '-stream_loop', '-1',
                '-i', $videoVisualPath,
                '-i', $audioPath,
                '-t', sprintf('%.2f', $durationSec),
                '-map', '0:v:0',
                '-map', '1:a:0',
                '-c:v', 'libx264',
                '-preset', 'veryfast',
                '-pix_fmt', 'yuv420p',
                '-r', '30',
                '-af', $filter,
                '-c:a', 'aac',
                '-b:a', '192k',
                '-ar', '44100',
                '-ac', '2',
                '-shortest',
                $outMp4,
            ]);
            $p->setTimeout(240);
            $p->run();

            return $p;
        };

        $proc = $runTrackFfmpeg($audioFilter);

        // Fallback cleanly without loudnorm if source audio is pure digital silence (avoids FFmpeg NaN in aac)
        if (! $proc->isSuccessful() || ! is_file($outMp4)) {
            $proc = $runTrackFfmpeg($fadeFilter);
        }

        if (! $proc->isSuccessful() || ! is_file($outMp4)) {
            throw new RuntimeException("FFmpeg gagal merender Track #{$track->position}: ".trim($proc->getErrorOutput()));
        }

        return [
            'path' => $outMp4,
            'duration_ms' => (int) round($durationSec * 1000),
        ];
    }

    private function prepareTrackVisualLoop(
        string $ffmpeg,
        MusicAlbum $album,
        MusicAlbumTrack $track,
        string $workDir,
        int $width,
        int $height,
        float $durationSec,
    ): string {
        $clips = is_array($track->video_clips) ? $track->video_clips : [];
        $shotVideoPaths = [];
        $shotImagePaths = [];

        foreach ($clips as $idx => $clip) {
            if (! is_array($clip)) {
                continue;
            }
            if (! empty($clip['video_asset_id'])) {
                $va = Asset::query()->find((int) $clip['video_asset_id']);
                if ($va !== null && Storage::disk($va->disk)->exists($va->path)) {
                    $p = "{$workDir}/t{$track->position}_shot_{$idx}.mp4";
                    file_put_contents($p, (string) Storage::disk($va->disk)->get($va->path));
                    $shotVideoPaths[] = $p;
                }
            }
            if (! empty($clip['image_asset_id'])) {
                $ia = Asset::query()->find((int) $clip['image_asset_id']);
                if ($ia !== null && Storage::disk($ia->disk)->exists($ia->path)) {
                    $ext = str_contains($ia->mime, 'jpeg') ? 'jpg' : 'png';
                    $p = "{$workDir}/t{$track->position}_shot_{$idx}.{$ext}";
                    file_put_contents($p, (string) Storage::disk($ia->disk)->get($ia->path));
                    $shotImagePaths[] = $p;
                }
            }
        }

        // Priority 1: uploaded shot videos from Google Flow
        if ($shotVideoPaths !== []) {
            $normalizedShots = [];
            foreach ($shotVideoPaths as $i => $rawMp4) {
                $normOut = "{$workDir}/t{$track->position}_norm_{$i}.mp4";
                $p = new Process([
                    $ffmpeg, '-y', '-i', $rawMp4,
                    '-vf', "scale={$width}:{$height}:force_original_aspect_ratio=increase,crop={$width}:{$height},setsar=1,fps=24",
                    '-an', '-c:v', 'libx264', '-preset', 'veryfast', '-pix_fmt', 'yuv420p',
                    $normOut,
                ]);
                $p->setTimeout(120);
                $p->run();
                if ($p->isSuccessful() && is_file($normOut)) {
                    $normalizedShots[] = $normOut;
                }
            }

            if ($normalizedShots !== []) {
                if (count($normalizedShots) === 1) {
                    return $normalizedShots[0];
                }
                $visualLoop = "{$workDir}/t{$track->position}_vis_loop.mp4";
                $concatTxt = "{$workDir}/t{$track->position}_vis_concat.txt";
                $lines = '';
                foreach ($normalizedShots as $ns) {
                    $lines .= "file '".str_replace("'", "'\\''", str_replace('\\', '/', $ns))."'\n";
                }
                file_put_contents($concatTxt, $lines);
                $cp = new Process([$ffmpeg, '-y', '-f', 'concat', '-safe', '0', '-i', $concatTxt, '-c', 'copy', $visualLoop]);
                $cp->setTimeout(120);
                $cp->run();
                if ($cp->isSuccessful() && is_file($visualLoop)) {
                    return $visualLoop;
                }
            }
        }

        // Priority 2: smooth anti-jitter Ken Burns (4x supersampling + easing + crossfade transitions)
        if ($shotImagePaths !== []) {
            $count = count($shotImagePaths);
            $perShotSec = $durationSec < 12.0
                ? max(2.0, $durationSec / max(1, $count))
                : max(10.0, min(30.0, $durationSec / max(1, $count)));
            $fps = 30;
            $frames = max(30, (int) ceil($perShotSec * $fps));
            $clipDur = $frames / $fps;
            $den = max(1, $frames - 1);
            $w4 = $width * 4;
            $h4 = $height * 4;

            $imgClips = [];
            foreach ($shotImagePaths as $i => $imgPath) {
                $clipOut = "{$workDir}/t{$track->position}_imgclip_{$i}.mp4";
                $ease = "0.5*(1-cos(PI*on/{$den}))";
                $motion = match ($i % 4) {
                    0 => "z='1.0+0.12*{$ease}':x='iw/2-(iw/zoom/2)':y='ih/2-(ih/zoom/2)'",
                    1 => "z='1.10':x='(iw-iw/zoom)*{$ease}':y='ih/2-(ih/zoom/2)'",
                    2 => "z='1.12-0.12*{$ease}':x='iw/2-(iw/zoom/2)':y='ih/2-(ih/zoom/2)'",
                    default => "z='1.10':x='(iw-iw/zoom)*(1-{$ease})':y='ih/2-(ih/zoom/2)'",
                };
                $zoomFilter = "scale={$w4}:{$h4}:force_original_aspect_ratio=increase,crop={$w4}:{$h4},setsar=1,"
                    ."zoompan={$motion}:d={$frames}:s={$width}x{$height}:fps={$fps},format=yuv420p";

                $ip = new Process([
                    $ffmpeg, '-y', '-i', $imgPath,
                    '-vf', $zoomFilter,
                    '-t', sprintf('%.2f', $clipDur),
                    '-an', '-c:v', 'libx264', '-preset', 'veryfast', '-pix_fmt', 'yuv420p', '-r', (string) $fps,
                    $clipOut,
                ]);
                $ip->setTimeout(180);
                $ip->run();
                if ($ip->isSuccessful() && is_file($clipOut)) {
                    $imgClips[] = $clipOut;
                }
            }

            if ($imgClips !== []) {
                if (count($imgClips) === 1) {
                    return $imgClips[0];
                }

                $visualLoop = "{$workDir}/t{$track->position}_img_loop.mp4";
                $fadeDur = min(1.2, max(0.4, $clipDur * 0.25));

                if (count($imgClips) <= 12 && ($clipDur - $fadeDur) >= 0.8) {
                    $cmd = [$ffmpeg, '-y'];
                    foreach ($imgClips as $ic) {
                        $cmd[] = '-i';
                        $cmd[] = $ic;
                    }

                    $filters = [];
                    $prevLabel = '[0:v]';
                    $step = $clipDur - $fadeDur;
                    $nClips = count($imgClips);

                    for ($k = 1; $k < $nClips; $k++) {
                        $offset = max(0.1, $k * $step);
                        $outLabel = $k === ($nClips - 1) ? '[vx]' : "[x{$k}]";
                        $filters[] = sprintf(
                            '%s[%d:v]xfade=transition=fade:duration=%.2f:offset=%.2f%s',
                            $prevLabel,
                            $k,
                            $fadeDur,
                            $offset,
                            $outLabel,
                        );
                        $prevLabel = $outLabel;
                    }
                    $filters[] = '[vx]format=yuv420p[vout]';

                    $cmd = array_merge($cmd, [
                        '-filter_complex', implode(';', $filters),
                        '-map', '[vout]',
                        '-c:v', 'libx264', '-preset', 'veryfast', '-pix_fmt', 'yuv420p', '-r', (string) $fps,
                        '-an', $visualLoop,
                    ]);
                    $xp = new Process($cmd);
                    $xp->setTimeout(240);
                    $xp->run();
                    if ($xp->isSuccessful() && is_file($visualLoop)) {
                        return $visualLoop;
                    }
                }

                $concatTxt = "{$workDir}/t{$track->position}_img_concat.txt";
                $lines = '';
                foreach ($imgClips as $ic) {
                    $lines .= "file '".str_replace("'", "'\\''", str_replace('\\', '/', $ic))."'\n";
                }
                file_put_contents($concatTxt, $lines);
                $cp = new Process([$ffmpeg, '-y', '-f', 'concat', '-safe', '0', '-i', $concatTxt, '-c', 'copy', $visualLoop]);
                $cp->setTimeout(120);
                $cp->run();
                if ($cp->isSuccessful() && is_file($visualLoop)) {
                    return $visualLoop;
                }
            }
        }

        // Priority 3: clean aesthetic dark studio backdrop MP4 loop (guaranteed non-empty output)
        $fallbackLoop = "{$workDir}/t{$track->position}_fallback.mp4";
        $fp = new Process([
            $ffmpeg, '-y',
            '-f', 'lavfi',
            '-i', "color=c=#0f172a:s={$width}x{$height}:d=6:r=24",
            '-vf', 'geq=r=\'15+10*sin(2*PI*T/6)\':g=\'23+8*cos(2*PI*T/6)\':b=\'42+18*sin(2*PI*T/6)\'',
            '-c:v', 'libx264', '-preset', 'veryfast', '-pix_fmt', 'yuv420p',
            $fallbackLoop,
        ]);
        $fp->setTimeout(60);
        $fp->run();

        if (! $fp->isSuccessful() || ! is_file($fallbackLoop)) {
            $simpleFp = new Process([
                $ffmpeg, '-y',
                '-f', 'lavfi',
                '-i', "color=c=#0f172a:s={$width}x{$height}:d=5:r=24",
                '-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p',
                $fallbackLoop,
            ]);
            $simpleFp->run();
        }

        return $fallbackLoop;
    }

    private function probeAudioDurationMs(string $path, int $defaultMs): int
    {
        $ffprobe = (string) config('studio.render.ffprobe_bin', 'ffprobe');
        $proc = new Process([
            $ffprobe,
            '-v', 'error',
            '-show_entries', 'format=duration',
            '-of', 'default=noprint_wrappers=1:nokey=1',
            $path,
        ]);
        $proc->setTimeout(20);
        $proc->run();

        if ($proc->isSuccessful()) {
            $sec = (float) trim($proc->getOutput());
            if ($sec > 0.5) {
                return (int) round($sec * 1000);
            }
        }

        return $defaultMs;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function dimensionsForAspect(string $aspect): array
    {
        return match ($aspect) {
            '9:16' => [720, 1280],
            '1:1' => [1080, 1080],
            default => [1280, 720],
        };
    }

    private function formatChapterTimestamp(int $totalSeconds): string
    {
        $hrs = intdiv($totalSeconds, 3600);
        $mins = intdiv($totalSeconds % 3600, 60);
        $secs = $totalSeconds % 60;

        if ($hrs > 0) {
            return sprintf('%d:%02d:%02d', $hrs, $mins, $secs);
        }

        return sprintf('%02d:%02d', $mins, $secs);
    }
}
