<?php

declare(strict_types=1);

namespace App\Services\Notification;

use App\Mail\AdminDiagnosticMail;
use App\Mail\WelcomeCreatorMail;
use App\Models\User;
use App\Services\WaResponderService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

final class RegistrationNotificationService
{
    public function __construct(
        private readonly WaResponderService $waResponder,
    ) {
    }

    /**
     * Dispatch welcome email + admin alert when a new user registers.
     */
    public function notifyNewRegistration(User $user): void
    {
        $this->sendWelcomeEmail($user);

        if (! empty($user->phone_wa)) {
            $this->sendWelcomeWhatsApp($user);
        }

        $this->sendAdminNewUserAlert($user, 'Pendaftaran Akun Baru');
    }

    /**
     * Send welcome WhatsApp notification when user saves their WhatsApp number.
     */
    public function notifyPhoneRegistered(User $user): void
    {
        $this->sendWelcomeWhatsApp($user);
        $this->sendAdminNewUserAlert($user, 'User Melengkapi Nomor WhatsApp');
    }

    public function sendWelcomeEmail(User $user): void
    {
        if (! app()->runningUnitTests() && str_ends_with(strtolower($user->email), '.test')) {
            return;
        }

        try {
            Mail::to($user->email)->send(new WelcomeCreatorMail($user));
        } catch (Throwable $e) {
            Log::warning('Gagal mengirim email sambutan user baru: '.$e->getMessage(), [
                'user_id' => $user->id,
            ]);
        }
    }

    public function sendWelcomeWhatsApp(User $user): void
    {
        if (empty($user->phone_wa)) {
            return;
        }

        $message = "*SELAMAT DATANG DI STUDIO PRODUKSI*\n\n"
            ."Halo Kak *{$user->name}*,\n"
            ."Akun Studio Produksi Anda telah aktif.\n\n"
            ."Email Login: {$user->email}\n"
            ."Bonus Kredit: *{$user->credit_balance} Kredit*\n\n"
            ."Mulai berkarya langsung melalui Dashboard:\n"
            .url('/dashboard');

        try {
            $this->waResponder->sendMessage($user->phone_wa, $message);
        } catch (Throwable $e) {
            Log::warning('Gagal mengirim WA sambutan ke user: '.$e->getMessage(), [
                'user_id' => $user->id,
            ]);
        }
    }

    public function sendAdminNewUserAlert(User $user, string $headline = 'Pendaftaran Akun Baru'): void
    {
        $adminPhone = config('services.wa_responder.admin_phone');
        $waText = $user->phone_wa ?: '(Belum diisi)';

        if (is_string($adminPhone) && trim($adminPhone) !== '') {
            $msg = "*{$headline} — Studio Produksi*\n\n"
                ."Nama: *{$user->name}*\n"
                ."Email: {$user->email}\n"
                ."No WA: {$waText}\n"
                ."Saldo: {$user->credit_balance} Kredit\n"
                .'Waktu: '.now()->format('d/m/Y H:i')." WIB\n\n"
                .'Kelola di Panel Admin: '.url('/admin');

            try {
                $this->waResponder->sendMessage($adminPhone, $msg);
            } catch (Throwable $e) {
                Log::warning('Gagal mengirim alert WA pendaftaran ke admin: '.$e->getMessage());
            }
        }

        $adminEmail = config('services.wa_responder.admin_email');
        if (
            is_string($adminEmail)
            && trim($adminEmail) !== ''
            && (app()->runningUnitTests() || ! str_ends_with(strtolower($adminEmail), '.test'))
        ) {
            $body = "{$headline} — Sinema Studio\n\n"
                ."Nama: {$user->name}\n"
                ."Email: {$user->email}\n"
                ."No WA: {$waText}\n"
                ."Saldo Kredit: {$user->credit_balance}\n"
                .'Panel Admin: '.url('/admin');

            try {
                Mail::to($adminEmail)->send(new AdminDiagnosticMail("{$headline} — Sinema Studio", $body));
            } catch (Throwable $e) {
                Log::warning('Gagal mengirim alert email pendaftaran ke admin: '.$e->getMessage());
            }
        }
    }
}
