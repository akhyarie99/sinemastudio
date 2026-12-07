<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

final class PrivacyController extends Controller
{
    public function terms(): Response
    {
        return Inertia::render('Legal/Page', [
            'kind' => 'terms',
            'title' => 'Ketentuan Penggunaan — Sinema Studio',
            'sections' => [
                ['heading' => '1. Kepemilikan Konten & Hak Cipta', 'body' => 'Pengguna bertanggung jawab penuh atas topik, naskah, gambar, audio, dan klip video yang diunggah maupun dihasilkan di Sinema Studio. Jangan mengunggah materi berhak cipta tanpa izin pemiliknya.'],
                ['heading' => '2. Penggunaan API Key Pihak Ketiga', 'body' => 'API key Google Gemini dan Cloudflare Workers AI yang Anda simpan dienkripsi di server dan hanya digunakan untuk menjalankan antrean generate atas permintaan Anda.'],
                ['heading' => '3. Kredit & Pembayaran', 'body' => 'Kredit yang dibeli berlaku selamanya dan tidak hangus. Kegagalan pemrosesan pada layanan berbayar (Gambar Pro / Image-to-Video) otomatis mengembalikan kredit Anda ke saldo.'],
            ],
        ]);
    }

    public function privacy(): Response
    {
        return Inertia::render('Legal/Page', [
            'kind' => 'privacy',
            'title' => 'Kebijakan Privasi — Sinema Studio',
            'sections' => [
                ['heading' => '1. Data yang Dikumpulkan', 'body' => 'Kami menyimpan nama, alamat email Google, avatar, data proyek, serta riwayat mutasi kredit untuk menjalankan layanan Sinema Studio.'],
                ['heading' => '2. Perlindungan Kredensial', 'body' => 'API key pengguna disimpan terenkripsi menggunakan AES-256 (Laravel Crypt), tidak pernah dikirim kembali ke browser, dan tidak pernah dicatat dalam log aplikasi.'],
                ['heading' => '3. Ekspor & Penghapusan Akun', 'body' => 'Anda berhak mengekspor salinan data proyek maupun menghapus akun kapan saja; seluruh aset dan identitas akan dianonimkan atau dihapus permanen paling lambat 30 hari.'],
            ],
        ]);
    }

    public function exportData(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'exported_at' => now()->toIso8601String(),
            'user' => [
                'uuid' => $user->uuid,
                'name' => $user->name,
                'email' => $user->email,
                'credit_balance' => $user->credit_balance,
                'locale' => $user->locale,
            ],
            'projects' => $user->projects()->get(['uuid', 'type', 'title', 'status', 'created_at']),
            'credit_ledger' => $user->creditLedger()->latest('id')->get(['delta', 'balance_after', 'reason', 'note', 'created_at']),
        ]);
    }

    public function deleteAccount(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        DB::transaction(function () use ($user): void {
            $user->apiKeys()->delete();
            $user->projects()->delete();
            $user->assets()->delete();
            $user->forceFill([
                'name' => 'Pengguna Terhapus',
                'email' => 'deleted-'.Str::uuid().'@deleted.local',
                'google_id' => null,
                'avatar_url' => null,
                'is_banned' => true,
                'banned_reason' => 'Akun dihapus oleh pengguna',
            ])->save();
        });

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => 'Akun berhasil dihapus dan dianonimkan.']);
    }
}
