<?php

declare(strict_types=1);

namespace App\Services\Autopilot;

use App\Enums\AssetKind;
use App\Enums\AssetSource;
use App\Enums\ProjectStatus;
use App\Models\Asset;
use App\Models\Project;
use App\Models\User;
use App\Services\Render\RenderQuotaService;
use App\Services\Studio\AssetService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;

final class AutopilotFfmpegRenderer
{
    public function __construct(
        private readonly RenderQuotaService $renderQuotaService,
        private readonly AssetService $assetService,
    ) {
    }

    /**
     * Render a Video AI project into MP4 on the server using FFmpeg, respecting user render quota/credits.
     *
     * @return array{rendered: bool, reason: string, asset: Asset|null}
     */
    public function renderVideoProject(User $user, Project $project, bool $allowCreditFallback): array
    {
        $auth = $this->renderQuotaService->authorize($user, $project);
        if (! $auth['allowed'] || ($auth['cost'] > 0 && ! $allowCreditFallback)) {
            return [
                'rendered' => false,
                'reason' => 'AWAITING_QUOTA',
                'asset' => null,
            ];
        }

        $token = (string) $auth['authorize_token'];
        $project->load(['scenes.voiceAsset', 'scenes.shots.imageAsset', 'scenes.shots.userAsset']);

        $ffmpeg = (string) config('studio.render.ffmpeg_bin', 'ffmpeg');
        [$width, $height] = $this->dimensionsForAspect($project->aspect_ratio);

        $workDir = storage_path('app/private/tmp_ffmpeg_'.Str::uuid());
        File::ensureDirectoryExists($workDir);

        try {
            $sceneFiles = [];
            $totalDurationMs = 0;

            foreach ($project->scenes as $sceneIdx => $scene) {
                $shots = $scene->shots;
                if ($shots->isEmpty()) {
                    continue;
                }

                $voiceAsset = $scene->voiceAsset;
                if ($voiceAsset === null || ! Storage::disk($voiceAsset->disk)->exists($voiceAsset->path)) {
                    throw new RuntimeException("Audio VO adegan #{$scene->position} tidak ditemukan untuk render.");
                }

                $audioBytes = (string) Storage::disk($voiceAsset->disk)->get($voiceAsset->path);
                $audioLocalPath = "{$workDir}/scene_{$sceneIdx}.wav";
                file_put_contents($audioLocalPath, $audioBytes);

                $sceneDurationMs = $scene->voice_duration_ms > 0
                    ? $scene->voice_duration_ms
                    : max(3000, (int) round((max(44, strlen($audioBytes) - 44) / (24000 * 2)) * 1000));
                $totalDurationMs += $sceneDurationMs;

                $sceneDurationSec = max(1.5, $sceneDurationMs / 1000);
                $shotCount = $shots->count();
                $xfadeDur = ($shotCount > 1 && $sceneDurationSec / $shotCount >= 1.4) ? 0.35 : 0.0;
                $shotDurationSec = max(1.2, ($sceneDurationSec + $xfadeDur * max(0, $shotCount - 1)) / $shotCount);
                $shotFrames = max(30, (int) ceil($shotDurationSec * 30));

                $assFile = "sub_{$sceneIdx}.ass";
                $assContent = $this->buildSceneAssSubtitles(
                    (string) ($scene->narration ?? ''),
                    $sceneDurationMs,
                    $width,
                    $height,
                );
                file_put_contents("{$workDir}/{$assFile}", $assContent);

                $inputs = [];
                $filterParts = [];
                $superW = $width * 2;
                $superH = $height * 2;

                foreach ($shots as $shotIdx => $shot) {
                    $imgAsset = $shot->userAsset ?? $shot->imageAsset;
                    if ($imgAsset === null || ! Storage::disk($imgAsset->disk)->exists($imgAsset->path)) {
                        throw new RuntimeException("Gambar shot #{$shot->position} adegan #{$scene->position} tidak ditemukan.");
                    }

                    $imgBytes = (string) Storage::disk($imgAsset->disk)->get($imgAsset->path);
                    $ext = pathinfo($imgAsset->path, PATHINFO_EXTENSION) ?: 'png';
                    $imgName = "s{$sceneIdx}_{$shotIdx}.{$ext}";
                    file_put_contents("{$workDir}/{$imgName}", $imgBytes);

                    $inputs[] = '-loop';
                    $inputs[] = '1';
                    $inputs[] = '-t';
                    $inputs[] = sprintf('%.3f', $shotDurationSec);
                    $inputs[] = '-i';
                    $inputs[] = $imgName;

                    $motion = $this->kenBurnsExpr($sceneIdx + $shotIdx, $shotFrames);
                    $filterParts[] = "[{$shotIdx}:v]scale={$superW}:{$superH}:force_original_aspect_ratio=increase:flags=bicubic,crop={$superW}:{$superH},setsar=1,"
                        ."zoompan={$motion}:s={$width}x{$height}:fps=30:d={$shotFrames},setpts=PTS-STARTPTS[v{$shotIdx}]";
                }

                $audioInputIdx = $shotCount;
                $inputs[] = '-i';
                $inputs[] = basename($audioLocalPath);

                $transTypes = ['fade', 'wipeleft', 'smoothleft', 'dissolve'];
                if ($shotCount === 1) {
                    $chainOut = 'v0';
                } elseif ($xfadeDur > 0) {
                    $prevLabel = 'v0';
                    $offsetAccum = 0.0;
                    for ($i = 1; $i < $shotCount; $i++) {
                        $offsetAccum += ($shotDurationSec - $xfadeDur);
                        $outLabel = "xf{$i}";
                        $tName = $transTypes[($sceneIdx + $i) % count($transTypes)];
                        $filterParts[] = sprintf(
                            '[%s][v%d]xfade=transition=%s:duration=%.2f:offset=%.3f[%s]',
                            $prevLabel,
                            $i,
                            $tName,
                            $xfadeDur,
                            max(0.1, $offsetAccum),
                            $outLabel,
                        );
                        $prevLabel = $outLabel;
                    }
                    $chainOut = $prevLabel;
                } else {
                    $concatInputs = implode('', array_map(fn (int $i): string => "[v{$i}]", range(0, $shotCount - 1)));
                    $filterParts[] = "{$concatInputs}concat=n={$shotCount}:v=1:a=0[vcat]";
                    $chainOut = 'vcat';
                }

                $fadeOutStart = max(0.2, $sceneDurationSec - 0.25);
                $assPart = $assContent !== '' ? ",ass={$assFile}" : '';
                $filterParts[] = sprintf(
                    '[%s]vignette=PI/6,fade=t=in:st=0:d=0.22,fade=t=out:st=%.3f:d=0.25%s,format=yuv420p[vout]',
                    $chainOut,
                    $fadeOutStart,
                    $assPart,
                );

                $sceneOutName = "scene_{$sceneIdx}.mp4";
                $sceneOut = "{$workDir}/{$sceneOutName}";

                $cmd = array_merge(
                    [$ffmpeg, '-y'],
                    $inputs,
                    [
                        '-filter_complex', implode(';', $filterParts),
                        '-map', '[vout]',
                        '-map', "{$audioInputIdx}:a",
                        '-r', '30',
                        '-c:v', 'libx264',
                        '-preset', 'veryfast',
                        '-crf', '23',
                        '-c:a', 'aac',
                        '-b:a', '128k',
                        '-ar', '44100',
                        '-ac', '2',
                        '-shortest',
                        $sceneOutName,
                    ],
                );

                $proc = new Process($cmd, $workDir);
                $proc->setTimeout(240);
                $proc->run();

                if (! $proc->isSuccessful() || ! is_file($sceneOut)) {
                    throw new RuntimeException('FFmpeg gagal merender adegan: '.trim($proc->getErrorOutput()));
                }

                $sceneFiles[] = $sceneOut;
            }

            if ($sceneFiles === []) {
                throw new RuntimeException('Tidak ada adegan valid yang bisa dirender FFmpeg.');
            }

            $finalMp4 = "{$workDir}/final.mp4";
            if (count($sceneFiles) === 1) {
                copy($sceneFiles[0], $finalMp4);
            } else {
                $concatLines = '';
                foreach ($sceneFiles as $sf) {
                    $escaped = str_replace("'", "'\\''", str_replace('\\', '/', $sf));
                    $concatLines .= "file '{$escaped}'\n";
                }
                $concatFile = "{$workDir}/scenes_concat.txt";
                file_put_contents($concatFile, $concatLines);

                $concatProc = new Process([
                    $ffmpeg,
                    '-y',
                    '-f', 'concat',
                    '-safe', '0',
                    '-i', $concatFile,
                    '-c', 'copy',
                    '-movflags', '+faststart',
                    $finalMp4,
                ]);
                $concatProc->setTimeout(240);
                $concatProc->run();

                if (! $concatProc->isSuccessful() || ! is_file($finalMp4)) {
                    throw new RuntimeException('FFmpeg gagal menggabungkan adegan: '.trim($concatProc->getErrorOutput()));
                }
            }

            $mp4Bytes = (string) file_get_contents($finalMp4);
            $storedAsset = $this->assetService->storeBytes(
                user: $user,
                bytes: $mp4Bytes,
                kind: AssetKind::Render,
                source: AssetSource::External,
                mime: 'video/mp4',
                extension: 'mp4',
                project: $project,
                durationMs: max(1000, $totalDurationMs),
            );

            $this->renderQuotaService->complete(
                $user,
                $token,
                $project->aspect_ratio,
                max(1000, $totalDurationMs),
            );

            $project->forceFill([
                'status' => ProjectStatus::Rendered,
                'progress_pct' => 100,
                'render_settings' => array_merge($project->render_settings ?? [], [
                    'rendered_mp4_asset_uuid' => $storedAsset->uuid,
                ]),
            ])->save();

            return [
                'rendered' => true,
                'reason' => 'OK',
                'asset' => $storedAsset,
            ];
        } finally {
            File::deleteDirectory($workDir);
        }
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function dimensionsForAspect(string $aspectRatio): array
    {
        return match ($aspectRatio) {
            '9:16' => [720, 1280],
            '1:1' => [720, 720],
            '4:5' => [720, 900],
            default => [1280, 720],
        };
    }

    private function kenBurnsExpr(int $seed, int $frames): string
    {
        $maxF = max(1, $frames - 1);

        return match ($seed % 4) {
            0 => "z='min(zoom+0.0014,1.14)':x='iw/2-(iw/zoom/2)':y='ih/2-(ih/zoom/2)'",
            1 => "z='if(lte(zoom,1.0),1.14,max(1.0,zoom-0.0014))':x='iw/2-(iw/zoom/2)':y='ih/2-(ih/zoom/2)'",
            2 => "z='1.10':x='(iw-iw/zoom)*(on/{$maxF})':y='ih/2-(ih/zoom/2)'",
            default => "z='1.10':x='(iw-iw/zoom)*(1-on/{$maxF})':y='ih/2-(ih/zoom/2)'",
        };
    }

    private function buildSceneAssSubtitles(string $narration, int $durationMs, int $width, int $height): string
    {
        $clean = trim((string) preg_replace('/\s+/', ' ', $narration));
        if ($clean === '' || $durationMs <= 0) {
            return '';
        }

        $words = preg_split('/\s+/', $clean, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) {
            return '';
        }

        $maxWords = $width < $height ? 5 : 7;
        $chunks = [];
        foreach (array_chunk($words, $maxWords) as $group) {
            $chunks[] = implode(' ', $group);
        }

        $totalWeight = max(1, array_sum(array_map('mb_strlen', $chunks)));
        $cursorMs = 0;
        $fontSize = (int) round(min($width, $height) * 0.056);
        $marginV = (int) round($height * 0.10);

        $header = "[Script Info]\n"
            ."ScriptType: v4.00+\n"
            ."PlayResX: {$width}\n"
            ."PlayResY: {$height}\n"
            ."\n"
            ."[V4+ Styles]\n"
            ."Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding\n"
            ."Style: Default,Arial,{$fontSize},&H0000D7FF,&H00FFFFFF,&H000F172A,&H960F172A,-1,0,0,0,100,100,0,0,1,3,1,2,36,36,{$marginV},1\n"
            ."\n"
            ."[Events]\n"
            ."Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n";

        $events = [];
        $count = count($chunks);
        foreach ($chunks as $idx => $text) {
            $isLast = $idx === $count - 1;
            $sliceMs = $isLast
                ? max(200, $durationMs - $cursorMs)
                : max(250, (int) round(($durationMs * max(1, mb_strlen($text))) / $totalWeight));
            $start = $this->formatAssTime($cursorMs);
            $end = $this->formatAssTime(min($durationMs, $cursorMs + $sliceMs));
            $safeText = str_replace(["\r", "\n", '{', '}'], [' ', ' ', '(', ')'], $text);
            $events[] = "Dialogue: 0,{$start},{$end},Default,,0,0,0,,{$safeText}";
            $cursorMs += $sliceMs;
        }

        return $header.implode("\n", $events)."\n";
    }

    private function formatAssTime(int $ms): string
    {
        $clamped = max(0, $ms);
        $hours = intdiv($clamped, 3600000);
        $mins = intdiv($clamped % 3600000, 60000);
        $secs = intdiv($clamped % 60000, 1000);
        $centis = intdiv($clamped % 1000, 10);

        return sprintf('%d:%02d:%02d.%02d', $hours, $mins, $secs, $centis);
    }
}
