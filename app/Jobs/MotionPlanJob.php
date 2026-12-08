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
            $actions = implode(', ', MotionPlanSanitizer::PRESET_ACTIONS);
            $expressions = implode(', ', MotionPlanSanitizer::PRESET_EXPRESSIONS);

            $characterRenderers = [
                'stickman',
                'stickman_prehistoric',
                'flat',
                'whiteboard',
                'papercut',
                'roblox_blocky',
                'muslim_flat',
                'dark_silhouette',
                'chibi_2d',
            ];
            $characterRule = in_array($renderer, $characterRenderers, true)
                ? '(6) WAJIB isi 1–2 aktor di SETIAP adegan (jangan pernah kosongkan actors) serta 1–3 objects relevan; '
                    ."variasikan action dari [{$actions}], expression dari [{$expressions}], serta variasi camera.move [zoom_in_pelan, zoom_out, pan_kiri, pan_kanan, follow_actor, handheld] dan transition_in [fade, slide, cut] agar antar-adegan terasa hidup dan berbeda sesuai narasi! "
                    .match ($renderer) {
                        'stickman_prehistoric' => 'Khusus Stickman Purba gunakan variant "purba" atau "anak_purba", props seperti [tombak, obor, kulit_hewan], dan objects seperti [api_unggun, mamut, jejak, batu, pohon, gua].',
                        'roblox_blocky' => 'Khusus Blocky 3D (Gaya Roblox) gunakan variant "dewasa", "wanita", atau "anak", props seperti [topi_biru, kacamata, tas, laptop, uang], dan objects relevan.',
                        'muslim_flat' => 'Khusus Muslim Flat (Tanpa Wajah) gunakan variant "dewasa" (peci/koko) atau "wanita" (hijab) dan latar damai seperti [taman, ruang_tamu, langit_malam, studio_minimal] serta props [buku, lampu_ide].',
                        default => 'Gunakan props relevan seperti [topi_biru, kacamata, tas, laptop, kopi, buku, mikrofon, lampu_ide] dan objects seperti [meja, pohon, gedung, jam, uang, grafik, lampu_ide, awan].',
                    }
            : '(6) Fokuskan pada dinamika visual & camera.move [zoom_in_pelan, zoom_out, pan_kiri, pan_kanan] sesuai narasi.';

            $system = "Sutradara animasi gaya \"{$styleName}\". {$directorPrompt} "
                ."Ubah naskah menjadi scene JSON v1 yang sinematik & bervariasi per adegan. Aturan WAJIB: "
                ."(1) Pertahankan kata-kata naskah PERSIS sama kata-per-kata (verbatim) pada field narration — JANGAN mengubah, menambah, atau meringkas satu kata pun, cukup pecah per kalimat/frasa alami antar adegan; "
                ."(2) Tiap adegan sekitar 3000–7000 ms; (3) maksimal 2 aktor/adegan; (4) judul besar maksimal 6 kata pada adegan pembuka/klimaks saja (kosongkan di adegan lain agar layar lega); "
                ."(5) pakai HANYA preset latar: [{$presets}] dengan background.variant 1, 2, atau 3 yang berganti mengikuti emosi cerita; "
                ."(6) Blocking & kamera WAJIB bervariasi tiap adegan: pos aktor di lantai [0.28..0.72, 0.76..0.79] berganti sisi kiri/tengah/kanan (jangan di sudut yg sama terus), scale 0.95 (wide) s.d. 1.28 (close-up), action & expression dinamis, camera.move bergantian [zoom_in_pelan, zoom_out, pan_kiri, pan_kanan, follow_actor, handheld], transition_in bergantian [fade, slide, cut]; "
                ."(7) Pilih warna palette hex (bg, accent, ink) yang unik & sesuai suasana cerita ini (mis. misteri gelap, ceria hangat, sejarah sepia, atau edukasi cerah). "
                ."{$characterRule} "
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
