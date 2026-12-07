<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\ApiKeyProvider;
use App\Enums\GenerationJobStatus;
use App\Enums\ProjectStatus;
use App\Models\GenerationJob;
use App\Models\MotionPlan;
use App\Models\Project;
use App\Models\UserApiKey;
use App\Providers\Ai\Contracts\TextProvider;
use App\Services\Keys\KeyPool;
use App\Services\Motion\MotionPlanSanitizer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

final class MotionPlanJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 2;

    public function __construct(
        public readonly int $generationJobId,
    ) {
        $this->onQueue('ai-text');
    }

    public function handle(
        KeyPool $keyPool,
        TextProvider $textProvider,
        MotionPlanSanitizer $sanitizer,
    ): void {
        $job = GenerationJob::query()->findOrFail($this->generationJobId);
        $job->forceFill([
            'status' => GenerationJobStatus::Running,
            'attempts' => $job->attempts + 1,
            'started_at' => now(),
        ])->save();

        try {
            $project = Project::query()->with(['motionStyle', 'motionPlan'])->findOrFail($job->project_id);
            $user = $job->user()->firstOrFail();

            $styleName = $project->motionStyle !== null ? $project->motionStyle->name : 'Stickman';
            $renderer = $project->motionStyle !== null ? $project->motionStyle->renderer : 'stickman';
            $directorPrompt = $project->motionStyle !== null ? $project->motionStyle->director_prompt : '';
            $scriptText = (string) ($job->payload['script_text'] ?? '');
            $orientation = (string) ($job->payload['orientation'] ?? '9:16');
            $directorNote = (string) ($job->payload['director_note'] ?? '');

            $presets = implode(', ', MotionPlanSanitizer::PRESET_BACKGROUNDS);

            $system = "Sutradara animasi gaya \"{$styleName}\". {$directorPrompt} "
                ."Ubah naskah menjadi scene JSON v1. Aturan WAJIB: "
                ."(1) Pertahankan kata-kata naskah PERSIS sama kata-per-kata (verbatim) pada field narration — JANGAN mengubah, menambah, atau meringkas satu kata pun, cukup pecah per kalimat/frasa alami antar adegan; "
                ."(2) Tiap adegan sekitar 3000–7000 ms; (3) maksimal 2 aktor/adegan; (4) judul besar maksimal 6 kata; "
                ."(5) pakai HANYA preset latar: [{$presets}]. "
                ."Orientasi: {$orientation}. Catatan sutradara: {$directorNote}";

            $userPrompt = "Naskah narasi:\n{$scriptText}";

            $rawPlan = $keyPool->runWithRotation(
                $user,
                ApiKeyProvider::Gemini,
                function (UserApiKey $key) use ($textProvider, $system, $userPrompt, $job): array {
                    $job->forceFill(['api_key_id' => $key->id])->save();

                    return $textProvider->generateJson($system, $userPrompt, MotionPlanSanitizer::schema(), $key);
                },
            );

            $sanitized = $sanitizer->sanitize(
                raw: $rawPlan,
                styleRenderer: $renderer,
                orientation: in_array($orientation, ['9:16', '16:9'], true) ? $orientation : '9:16',
                audioDurationMs: $project->motionPlan?->audio_duration_ms,
            );

            $planModel = MotionPlan::query()->updateOrCreate(
                ['project_id' => $project->id],
                [
                    'plan' => $sanitized['plan'],
                    'auto_fix_log' => $sanitized['fixes'],
                    'version' => ($project->motionPlan !== null ? $project->motionPlan->version : 0) + 1,
                ],
            );

            $project->forceFill([
                'status' => ProjectStatus::Scripted,
                'aspect_ratio' => $orientation,
                'render_settings' => array_merge($project->render_settings ?? [], [
                    'motion_script' => $scriptText,
                    'show_subtitle' => (bool) ($job->payload['show_subtitle'] ?? true),
                    'director_note' => $directorNote,
                ]),
            ])->save();

            $job->forceFill([
                'status' => GenerationJobStatus::Succeeded,
                'result' => [
                    'plan' => $planModel->plan,
                    'auto_fix_log' => $planModel->auto_fix_log,
                ],
                'finished_at' => now(),
            ])->save();
        } catch (Throwable $e) {
            $job->forceFill([
                'status' => GenerationJobStatus::Failed,
                'error_code' => 'MOTION_PLAN_FAILED',
                'error_message' => $e->getMessage(),
                'finished_at' => now(),
            ])->save();
        }
    }
}
