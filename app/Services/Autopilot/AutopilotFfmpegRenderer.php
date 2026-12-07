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

                $shotDurationSec = max(1.2, ($sceneDurationMs / 1000) / $shots->count());
                $concatImageTxt = '';

                foreach ($shots as $shotIdx => $shot) {
                    $imgAsset = $shot->userAsset ?? $shot->imageAsset;
                    if ($imgAsset === null || ! Storage::disk($imgAsset->disk)->exists($imgAsset->path)) {
                        throw new RuntimeException("Gambar shot #{$shot->position} adegan #{$scene->position} tidak ditemukan.");
                    }

                    $imgBytes = (string) Storage::disk($imgAsset->disk)->get($imgAsset->path);
                    $ext = pathinfo($imgAsset->path, PATHINFO_EXTENSION) ?: 'png';
                    $imgLocalPath = "{$workDir}/s{$sceneIdx}_{$shotIdx}.{$ext}";
                    file_put_contents($imgLocalPath, $imgBytes);

                    $escapedPath = str_replace("'", "'\\''", str_replace('\\', '/', $imgLocalPath));
                    $concatImageTxt .= "file '{$escapedPath}'\n";
                    $concatImageTxt .= sprintf("duration %.3f\n", $shotDurationSec);
                    if ($shotIdx === $shots->count() - 1) {
                        $concatImageTxt .= "file '{$escapedPath}'\n";
                    }
                }

                $listPath = "{$workDir}/imgs_{$sceneIdx}.txt";
                file_put_contents($listPath, $concatImageTxt);

                $sceneOut = "{$workDir}/scene_{$sceneIdx}.mp4";
                $vf = "scale={$width}:{$height}:force_original_aspect_ratio=increase,crop={$width}:{$height},setsar=1,format=yuv420p";

                $proc = new Process([
                    $ffmpeg,
                    '-y',
                    '-f', 'concat',
                    '-safe', '0',
                    '-i', $listPath,
                    '-i', $audioLocalPath,
                    '-vf', $vf,
                    '-r', '30',
                    '-c:v', 'libx264',
                    '-preset', 'veryfast',
                    '-crf', '23',
                    '-c:a', 'aac',
                    '-b:a', '128k',
                    '-ar', '44100',
                    '-ac', '2',
                    '-shortest',
                    $sceneOut,
                ]);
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
}
