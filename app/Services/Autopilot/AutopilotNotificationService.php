<?php

declare(strict_types=1);

namespace App\Services\Autopilot;

use App\Models\ContentScheduleItem;
use App\Services\WaResponderService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

final class AutopilotNotificationService
{
    public function __construct(
        private readonly WaResponderService $waResponder,
    ) {
    }

    public function notifyReadyForReview(ContentScheduleItem $item): void
    {
        $user = $item->user;
        $title = $item->project !== null ? $item->project->title : $item->topic;
        $score = (int) ($item->qa_report['score'] ?? 100);
        $summary = (string) ($item->qa_report['summary'] ?? 'Hasil generate lolos pengecekan kualitas.');
        $url = url('/autopilot');

        $message = "*AUTOPILOT QA LOLOS — SIAP REVIEW*\n\n"
            ."Judul: *{$title}*\n"
            ."Skor QA: *{$score}%*\n"
            ."Catatan: {$summary}\n\n"
            ."Buka Jadwal Autopilot untuk menyetujui & merender:\n{$url}";

        $this->deliver($user->email, $user->phone_wa, "[Studio Produksi] QA Lolos Siap Review: {$title}", $message);
    }

    public function notifyCompleted(ContentScheduleItem $item): void
    {
        $user = $item->user;
        $title = $item->project !== null ? $item->project->title : $item->topic;
        $outputLabel = $item->project_type->value === 'voice' ? 'Audio .WAV' : 'Video MP4 / Studio';
        $url = url('/autopilot');

        $message = "*AUTOPILOT SELESAI — SIAP DOWNLOAD / UPLOAD*\n\n"
            ."Judul: *{$title}*\n"
            ."Hasil: {$outputLabel}\n"
            ."Jadwal Tayang: {$item->scheduled_for->format('d/m/Y H:i')} WIB\n\n"
            ."Unduh file & salin metadata SEO di:\n{$url}";

        $this->deliver($user->email, $user->phone_wa, "[Studio Produksi] Konten Siap Download: {$title}", $message);
    }

    public function notifyAttention(ContentScheduleItem $item, string $reason): void
    {
        $user = $item->user;
        $title = $item->project !== null ? $item->project->title : $item->topic;
        $url = url('/autopilot');

        $message = "*PERHATIAN JADWAL AUTOPILOT*\n\n"
            ."Judul: *{$title}*\n"
            ."Status: {$reason}\n\n"
            ."Periksa antrean di:\n{$url}";

        $this->deliver($user->email, $user->phone_wa, "[Studio Produksi] Perhatian Jadwal: {$title}", $message);
    }

    private function deliver(string $email, ?string $phoneWa, string $subject, string $message): void
    {
        if (! empty($phoneWa)) {
            try {
                $this->waResponder->sendMessage($phoneWa, $message);
            } catch (Throwable $e) {
                Log::warning('Autopilot WA notification failed: '.$e->getMessage());
            }
        }

        if (! app()->runningUnitTests() && str_ends_with(strtolower($email), '.test')) {
            return;
        }

        try {
            Mail::raw($message, static function ($mail) use ($email, $subject): void {
                $mail->to($email)->subject($subject);
            });
        } catch (Throwable $e) {
            Log::warning('Autopilot email notification failed: '.$e->getMessage());
        }
    }
}
