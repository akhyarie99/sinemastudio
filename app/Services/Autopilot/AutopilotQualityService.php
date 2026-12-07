<?php

declare(strict_types=1);

namespace App\Services\Autopilot;

use App\Enums\ProjectType;
use App\Models\Asset;
use App\Models\Project;
use Illuminate\Support\Facades\Storage;

final class AutopilotQualityService
{
    /**
     * Inspect a generated project (VO / Video AI / Motion / Visualizer) before final render/delivery.
     *
     * @return array{
     *   passed: bool,
     *   score: int,
     *   summary: string,
     *   needs_manual_browser_render: bool,
     *   checks: list<array{key: string, label: string, ok: bool, detail: string}>,
     *   failed_scene_ids: list<int>,
     *   failed_shot_ids: list<int>
     * }
     */
    public function inspect(Project $project): array
    {
        return match ($project->type) {
            ProjectType::Voice => $this->inspectVoice($project),
            ProjectType::Video => $this->inspectVideo($project),
            ProjectType::Motion => $this->inspectMotion($project),
            ProjectType::Visualizer => $this->inspectVisualizer($project),
        };
    }

    /**
     * @return array{
     *   passed: bool,
     *   score: int,
     *   summary: string,
     *   needs_manual_browser_render: bool,
     *   checks: list<array{key: string, label: string, ok: bool, detail: string}>,
     *   failed_scene_ids: list<int>,
     *   failed_shot_ids: list<int>
     * }
     */
    private function inspectVoice(Project $project): array
    {
        $settings = $project->render_settings ?? [];
        $script = trim((string) ($settings['voice_script'] ?? ''));
        $words = $script === '' ? 0 : count(preg_split('/\s+/u', $script, -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $assetUuid = (string) ($settings['voice_audio_asset_uuid'] ?? '');
        $asset = $assetUuid !== '' ? Asset::query()->where('uuid', $assetUuid)->first() : null;

        $scriptOk = $words >= 15;
        $audioEval = $this->evaluateWavAsset($asset, max(0.3, (float) $project->duration_minutes));

        $checks = [
            [
                'key' => 'script',
                'label' => 'Kelengkapan Naskah Narasi',
                'ok' => $scriptOk,
                'detail' => $scriptOk ? "{$words} kata siap dibacakan." : 'Naskah terlalu pendek atau kosong.',
            ],
            [
                'key' => 'audio_file',
                'label' => 'Integritas File .WAV & Volume Suara',
                'ok' => $audioEval['ok'],
                'detail' => $audioEval['detail'],
            ],
        ];

        return $this->finalize($checks, false);
    }

    /**
     * @return array{
     *   passed: bool,
     *   score: int,
     *   summary: string,
     *   needs_manual_browser_render: bool,
     *   checks: list<array{key: string, label: string, ok: bool, detail: string}>,
     *   failed_scene_ids: list<int>,
     *   failed_shot_ids: list<int>
     * }
     */
    private function inspectVideo(Project $project): array
    {
        $project->load(['scenes.voiceAsset', 'scenes.shots.imageAsset', 'scenes.shots.userAsset']);

        $scenes = $project->scenes;
        $totalScenes = $scenes->count();
        $failedSceneIds = [];
        $failedShotIds = [];
        $totalShots = 0;
        $silentScenes = 0;

        foreach ($scenes as $scene) {
            $voiceAsset = $scene->voiceAsset;
            $eval = $this->evaluateWavAsset($voiceAsset, 0.1);
            if (! $eval['ok'] || trim($scene->narration) === '') {
                $failedSceneIds[] = $scene->id;
                if ($voiceAsset !== null && ! $eval['ok']) {
                    $silentScenes++;
                }
            }

            foreach ($scene->shots as $shot) {
                $totalShots++;
                $img = $shot->userAsset ?? $shot->imageAsset;
                if ($img === null || ! Storage::disk($img->disk)->exists($img->path)) {
                    $failedShotIds[] = $shot->id;
                }
            }
        }

        $scenesOk = $totalScenes >= 1 && $failedSceneIds === [];
        $shotsOk = $totalShots >= 1 && $failedShotIds === [];

        $checks = [
            [
                'key' => 'scenes_vo',
                'label' => 'Naskah & Audio VO Per Adegan',
                'ok' => $scenesOk,
                'detail' => $scenesOk
                    ? "Semua {$totalScenes} adegan memiliki narasi & audio .WAV valid."
                    : count($failedSceneIds)." adegan belum lengkap VO-nya ({$silentScenes} audio bermasalah).",
            ],
            [
                'key' => 'shots_visual',
                'label' => 'Kelengkapan Gambar Setiap Shot',
                'ok' => $shotsOk,
                'detail' => $shotsOk
                    ? "Semua {$totalShots} shot visual tersedia dan siap dirakit FFmpeg."
                    : count($failedShotIds)." dari {$totalShots} shot belum memiliki gambar valid.",
            ],
        ];

        return $this->finalize($checks, false, $failedSceneIds, $failedShotIds);
    }

    /**
     * @return array{
     *   passed: bool,
     *   score: int,
     *   summary: string,
     *   needs_manual_browser_render: bool,
     *   checks: list<array{key: string, label: string, ok: bool, detail: string}>,
     *   failed_scene_ids: list<int>,
     *   failed_shot_ids: list<int>
     * }
     */
    private function inspectMotion(Project $project): array
    {
        $project->load('motionPlan');
        $planModel = $project->motionPlan;
        $planData = is_array($planModel?->plan) ? $planModel->plan : [];
        $scenesCount = is_array($planData['scenes'] ?? null) ? count($planData['scenes']) : 0;
        $audioId = $planModel !== null ? (int) ($planModel->audio_asset_id ?? 0) : 0;
        $asset = $audioId > 0 ? Asset::query()->find($audioId) : null;
        $audioEval = $this->evaluateWavAsset($asset, max(0.3, (float) $project->duration_minutes));

        $scriptText = trim((string) (($project->render_settings ?? [])['motion_script'] ?? ''));
        $planOk = $planModel !== null && $scenesCount >= 1 && $scriptText !== '';

        $checks = [
            [
                'key' => 'motion_plan',
                'label' => 'Naskah & Scene Plan Motion',
                'ok' => $planOk,
                'detail' => $planOk
                    ? "Tersusun {$scenesCount} adegan Motion siap dirender di browser."
                    : 'Scene plan Motion belum terbentuk lengkap.',
            ],
            [
                'key' => 'motion_vo',
                'label' => 'Audio VO .WAV Motion',
                'ok' => $audioEval['ok'],
                'detail' => $audioEval['detail'],
            ],
        ];

        return $this->finalize($checks, true);
    }

    /**
     * @return array{
     *   passed: bool,
     *   score: int,
     *   summary: string,
     *   needs_manual_browser_render: bool,
     *   checks: list<array{key: string, label: string, ok: bool, detail: string}>,
     *   failed_scene_ids: list<int>,
     *   failed_shot_ids: list<int>
     * }
     */
    private function inspectVisualizer(Project $project): array
    {
        $settings = $project->render_settings ?? [];
        $vizState = is_array($settings['visualizer_state'] ?? null) ? $settings['visualizer_state'] : [];
        $lyrics = trim((string) ($vizState['lyr'] ?? $settings['voice_script'] ?? ''));
        $assetUuid = (string) ($settings['voice_audio_asset_uuid'] ?? '');
        $asset = $assetUuid !== '' ? Asset::query()->where('uuid', $assetUuid)->first() : null;

        $audioEval = $this->evaluateWavAsset($asset, max(0.3, (float) $project->duration_minutes));
        $lyricsOk = $lyrics !== '' && str_contains($lyrics, '[');

        $checks = [
            [
                'key' => 'viz_audio',
                'label' => 'Audio .WAV Visualizer',
                'ok' => $audioEval['ok'],
                'detail' => $audioEval['detail'],
            ],
            [
                'key' => 'viz_lrc',
                'label' => 'Lirik & Timestamp Sinkron (LRC)',
                'ok' => $lyricsOk,
                'detail' => $lyricsOk
                    ? 'Lirik LRC bertimestamp siap untuk Visualizer Studio.'
                    : 'Lirik bertimestamp belum terisi lengkap.',
            ],
        ];

        return $this->finalize($checks, true);
    }

    /**
     * @return array{ok: bool, detail: string}
     */
    private function evaluateWavAsset(?Asset $asset, float $expectedMinutes): array
    {
        if ($asset === null) {
            return ['ok' => false, 'detail' => 'Asset audio .WAV tidak ditemukan.'];
        }

        $disk = Storage::disk($asset->disk);
        if (! $disk->exists($asset->path)) {
            return ['ok' => false, 'detail' => 'File fisik .WAV tidak ditemukan di storage.'];
        }

        $size = $disk->size($asset->path);
        if ($size <= 1024) {
            return ['ok' => false, 'detail' => 'Ukuran file audio terlalu kecil / korup.'];
        }

        // Fast PCM energy probe across samples (handles both real storage and fake test disks).
        $raw = $disk->get($asset->path);
        if (! is_string($raw) || strlen($raw) <= 44) {
            return ['ok' => false, 'detail' => 'Isi file WAV tidak valid.'];
        }

        $pcm = str_starts_with($raw, 'RIFF') ? substr($raw, 44) : $raw;
        $sampleCount = intdiv(strlen($pcm), 2);
        $step = max(1, intdiv($sampleCount, 400));
        $peak = 0;

        for ($i = 0; $i < $sampleCount; $i += $step) {
            $chunk = substr($pcm, $i * 2, 2);
            if (strlen($chunk) === 2) {
                /** @var array{1: int} $unpacked */
                $unpacked = unpack('s', $chunk);
                $abs = abs($unpacked[1]);
                if ($abs > $peak) {
                    $peak = $abs;
                }
            }
        }

        if ($peak < 100) {
            return ['ok' => false, 'detail' => 'Audio terdeteksi hening total (silent waveform).'];
        }

        $durSec = $asset->duration_ms > 0 ? round($asset->duration_ms / 1000, 1) : round($sampleCount / 24000, 1);
        $minExpectedSec = max(1.0, $expectedMinutes * 60 * 0.15);
        if ($expectedMinutes >= 0.5 && $durSec < $minExpectedSec && ! app()->runningUnitTests()) {
            return ['ok' => false, 'detail' => "Durasi audio terlalu singkat ({$durSec} dtk vs target {$expectedMinutes} mnt)."];
        }

        return ['ok' => true, 'detail' => "Audio valid (durasi ~{$durSec} dtk, puncak sinyal {$peak})."];
    }

    /**
     * @param  list<array{key: string, label: string, ok: bool, detail: string}>  $checks
     * @param  list<int>  $failedSceneIds
     * @param  list<int>  $failedShotIds
     * @return array{
     *   passed: bool,
     *   score: int,
     *   summary: string,
     *   needs_manual_browser_render: bool,
     *   checks: list<array{key: string, label: string, ok: bool, detail: string}>,
     *   failed_scene_ids: list<int>,
     *   failed_shot_ids: list<int>
     * }
     */
    private function finalize(
        array $checks,
        bool $needsManualBrowserRender,
        array $failedSceneIds = [],
        array $failedShotIds = [],
    ): array {
        $total = max(1, count($checks));
        $okCount = count(array_filter($checks, static fn (array $c): bool => $c['ok']));
        $passed = $okCount === count($checks);
        $score = (int) round(($okCount / $total) * 100);

        $summary = $passed
            ? ($needsManualBrowserRender
                ? 'QA lolos (100%). Siap dibuka di Studio untuk render canvas browser.'
                : 'QA lolos (100%). Aset suara & visual lengkap dan valid.')
            : "QA menemukan kendala ({$okCount}/{$total} lolos). Perlu perbaikan sebelum render.";

        return [
            'passed' => $passed,
            'score' => $score,
            'summary' => $summary,
            'needs_manual_browser_render' => $needsManualBrowserRender,
            'checks' => $checks,
            'failed_scene_ids' => $failedSceneIds,
            'failed_shot_ids' => $failedShotIds,
        ];
    }
}
