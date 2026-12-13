<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\ApiKeyProvider;
use App\Enums\GenerationJobStatus;
use App\Enums\ProjectStatus;
use App\Models\GenerationJob;
use App\Models\Project;
use App\Models\UserApiKey;
use App\Providers\Ai\Contracts\TextProvider;
use App\Services\Keys\KeyPool;
use App\Services\Podcast\PodcastStudioService;
use App\Services\Studio\ArabicTashkeelService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

final class GeneratePodcastScriptJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 2;

    public int $timeout = 120;

    public function __construct(
        public readonly int $generationJobId,
    ) {
        $this->onQueue('ai-text');
    }

    public function handle(
        KeyPool $keyPool,
        TextProvider $textProvider,
        ArabicTashkeelService $tashkeel,
    ): void {
        $job = GenerationJob::query()->findOrFail($this->generationJobId);
        $job->forceFill([
            'status' => GenerationJobStatus::Running,
            'attempts' => $job->attempts + 1,
            'started_at' => now(),
        ])->save();

        try {
            $project = Project::query()->findOrFail($job->project_id);
            $user = $job->user()->firstOrFail();

            $idea = (string) ($job->payload['idea'] ?? $project->topic ?? '');
            $minutes = max(0.5, min(15.0, (float) ($job->payload['duration_minutes'] ?? $project->duration_minutes)));
            $wpm = (int) config('studio.voice.words_per_minute', 130);
            $targetWords = max(70, (int) round($minutes * $wpm));
            $style = trim((string) ($job->payload['podcast_style'] ?? 'ngobrol_santai'));
            $hostName = trim((string) ($job->payload['host_name'] ?? 'Dimas')) ?: 'Dimas';
            $guestName = trim((string) ($job->payload['guest_name'] ?? 'Nadia')) ?: 'Nadia';
            $tone = trim((string) ($job->payload['tone'] ?? ''));

            $styleLabel = match ($style) {
                'tanya_jawab' => 'Tanya-Jawab / Wawancara Mendalam (Host menggali pertanyaan kritis & praktis, Tamu menjawab detail)',
                'debat_seru' => 'Diskusi / Debat Sehat (dua sudut pandang kontras yang saling menanggapi hidup dan dinamis)',
                'kajian_islami' => 'Kajian Islami & Hikmah (adem, santun, penuh refleksi, boleh menyelipkan dalil/doa Arab berharakat lengkap)',
                'storytelling_duo' => 'Storytelling 2 Karakter (bercerita bergantian membangun suasana dramatis/seru)',
                default => 'Obrolan Podcast Santai (hangat, akrab, natural seperti obrolan dua sahabat)',
            };

            $toneNote = $tone !== '' ? "Catatan gaya tambahan: {$tone}. " : '';
            $arabicRule = ArabicTashkeelService::promptInstruction($project->language_code, $idea.' '.$tone.' '.$style);
            $targetTurns = max(6, min(28, (int) round($minutes * 6)));

            $system = 'Kamu penulis naskah dialog podcast sekaligus sutradara storyboard kamera profesional untuk 2 pembicara: '
                ."\"host\" (nama: {$hostName}) dan \"guest\" (nama: {$guestName}). "
                ."Gaya podcast: {$styleLabel}. {$toneNote}{$arabicRule}"
                ."Buat dialog interaktif timbal-balik yang natural sekitar {$targetTurns} giliran bicara (±{$targetWords} kata total). "
                .'JANGAN tulis label nama di dalam isi "text" (mis. jangan tulis "Host:" atau "Dimas:"), cukup tulis kalimat yang diucapkan masing-masing. '
                .'Sertakan juga: '
                .'1) host_dna, guest_dna, studio_dna dalam bahasa Inggris deskriptif yang konsisten (usia, wajah, pakaian/hijab, mikrofon/latar). '
                .'2) Pada tiap turn, isi "emotion" (santai|antusias|serius|senyum|kaget|tenang), '
                .'"camera_angle" bervariasi antar-giliran agar tidak monoton (wide_two_shot|mcu_host|mcu_guest|ots_host|ots_guest|broll_cinematic), '
                .'"image_prompt" (bahasa Inggris sinematik menggambarkan frame shot tersebut), dan '
                .'"flow_prompt" (bahasa Inggris khusus Image-to-Video Veo/Google Flow: gerakan bicara alami, gestur tangan, pergerakan kamera halus, dan wajib menjaga wajah/pakaian karakter serta ruang studio identik).';

            $userPrompt = "Topik Podcast: {$idea}\nBahasa: {$project->language_code}\nTarget kata: ±{$targetWords} kata ({$minutes} menit).";

            $schema = [
                'type' => 'object',
                'required' => ['title', 'host_dna', 'guest_dna', 'studio_dna', 'turns'],
                'properties' => [
                    'title' => ['type' => 'string'],
                    'host_dna' => ['type' => 'string'],
                    'guest_dna' => ['type' => 'string'],
                    'studio_dna' => ['type' => 'string'],
                    'turns' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'required' => ['speaker', 'emotion', 'camera_angle', 'image_prompt', 'flow_prompt', 'text'],
                            'properties' => [
                                'speaker' => ['type' => 'string'],
                                'emotion' => ['type' => 'string'],
                                'camera_angle' => ['type' => 'string'],
                                'image_prompt' => ['type' => 'string'],
                                'flow_prompt' => ['type' => 'string'],
                                'text' => ['type' => 'string'],
                            ],
                        ],
                    ],
                ],
            ];

            $result = $keyPool->runWithRotation(
                $user,
                ApiKeyProvider::Gemini,
                function (UserApiKey $key) use ($textProvider, $system, $userPrompt, $schema, $job): array {
                    $job->forceFill(['api_key_id' => $key->id])->save();

                    return $textProvider->generateJson($system, $userPrompt, $schema, $key);
                },
            );

            $existingState = is_array($project->render_settings['podcast_state'] ?? null)
                ? $project->render_settings['podcast_state']
                : [];

            $hostDna = trim((string) ($existingState['host_dna'] ?? '')) ?: trim((string) ($result['host_dna'] ?? ''));
            $guestDna = trim((string) ($existingState['guest_dna'] ?? '')) ?: trim((string) ($result['guest_dna'] ?? ''));
            $studioDna = trim((string) ($existingState['studio_dna'] ?? '')) ?: trim((string) ($result['studio_dna'] ?? ''));

            $lockState = [
                'host_dna' => $hostDna,
                'guest_dna' => $guestDna,
                'studio_dna' => $studioDna,
            ];

            $rawTurns = is_array($result['turns'] ?? null) ? $result['turns'] : [];
            $cleanTurns = [];

            foreach ($rawTurns as $idx => $item) {
                if (! is_array($item)) {
                    continue;
                }
                $text = trim((string) ($item['text'] ?? ''));
                if ($text === '') {
                    continue;
                }
                if (ArabicTashkeelService::needsTashkeel($text)) {
                    $text = $tashkeel->vocalize($user, $text);
                }
                $text = ArabicTashkeelService::formatMultilingualLines($text);

                $rawSpeaker = strtolower(trim((string) ($item['speaker'] ?? '')));
                $speaker = match (true) {
                    in_array($rawSpeaker, ['guest', 'tamu', 'cohost', 'narasumber'], true) => 'guest',
                    in_array($rawSpeaker, ['host', 'pembawa_acara'], true) => 'host',
                    default => $idx % 2 === 0 ? 'host' : 'guest',
                };

                $emotion = strtolower(trim((string) ($item['emotion'] ?? 'santai')));
                if (! in_array($emotion, ['santai', 'antusias', 'serius', 'senyum', 'kaget', 'tenang'], true)) {
                    $emotion = 'santai';
                }

                $allowedAngles = ['wide_two_shot', 'mcu_host', 'mcu_guest', 'ots_host', 'ots_guest', 'broll_cinematic'];
                $cameraAngle = strtolower(trim((string) ($item['camera_angle'] ?? '')));
                if (! in_array($cameraAngle, $allowedAngles, true)) {
                    $cameraAngle = $idx === 0
                        ? 'wide_two_shot'
                        : ($speaker === 'host' ? ($idx % 3 === 0 ? 'ots_host' : 'mcu_host') : ($idx % 3 === 0 ? 'ots_guest' : 'mcu_guest'));
                }

                $lockPrefix = PodcastStudioService::buildLockPrefix($lockState, $speaker, $cameraAngle);
                $rawImgPrompt = trim((string) ($item['image_prompt'] ?? '')) ?: "Cinematic podcast frame ({$cameraAngle}), speaker talking expressively.";
                $rawFlowPrompt = trim((string) ($item['flow_prompt'] ?? '')) ?: "Subtle cinematic camera push-in, speaker talking naturally with expressive hand gestures, keep face, clothing and studio identical.";

                $cleanTurns[] = [
                    'speaker' => $speaker,
                    'emotion' => $emotion,
                    'camera_angle' => $cameraAngle,
                    'image_prompt' => trim("{$lockPrefix} {$rawImgPrompt}"),
                    'flow_prompt' => trim("{$lockPrefix} {$rawFlowPrompt}"),
                    'text' => $text,
                ];
            }

            $timedTurns = PodcastStudioService::estimateTurnTimings($cleanTurns);
            $title = trim((string) ($result['title'] ?? '')) ?: $project->title;

            $nextState = PodcastStudioService::defaultState(array_merge($existingState, [
                'podcast_style' => $style,
                'host_name' => $hostName,
                'guest_name' => $guestName,
                'host_dna' => $hostDna !== '' ? $hostDna : ($existingState['host_dna'] ?? ''),
                'guest_dna' => $guestDna !== '' ? $guestDna : ($existingState['guest_dna'] ?? ''),
                'studio_dna' => $studioDna !== '' ? $studioDna : ($existingState['studio_dna'] ?? ''),
                'tone' => $tone,
                'turns' => $timedTurns,
            ]));

            $project->forceFill([
                'title' => $title,
                'topic' => $idea,
                'duration_minutes' => $minutes,
                'status' => ProjectStatus::Scripted,
                'render_settings' => array_merge($project->render_settings ?? [], [
                    'podcast_state' => $nextState,
                ]),
            ])->save();

            $job->forceFill([
                'status' => GenerationJobStatus::Succeeded,
                'result' => [
                    'title' => $title,
                    'turns' => $timedTurns,
                ],
                'finished_at' => now(),
            ])->save();
        } catch (Throwable $e) {
            $job->forceFill([
                'status' => GenerationJobStatus::Failed,
                'error_code' => 'PODCAST_SCRIPT_FAILED',
                'error_message' => $e->getMessage(),
                'finished_at' => now(),
            ])->save();
        }
    }
}
