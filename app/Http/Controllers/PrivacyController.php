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
            'title' => 'Ketentuan Penggunaan / Terms of Service',
            'sections' => [
                [
                    'heading' => '1. Kepemilikan Konten & Hak Cipta',
                    'body' => 'Pengguna bertanggung jawab penuh atas topik, naskah, gambar, audio, dan klip video yang diunggah maupun dihasilkan di Studio Produksi. Jangan mengunggah atau menerbitkan materi berhak cipta tanpa izin pemiliknya.',
                ],
                [
                    'heading' => '2. Penggunaan API Key & Koneksi Pihak Ketiga',
                    'body' => 'API key Google Gemini dan Cloudflare Workers AI maupun token OAuth Google Drive / YouTube yang Anda simpan dienkripsi AES-256 di server dan hanya digunakan untuk menjalankan generate, backup, atau publikasi video atas perintah eksplisit Anda.',
                ],
                [
                    'heading' => '3. Kepatuhan YouTube API Services (Terms of Service)',
                    'body' => 'Dengan menghubungkan Channel YouTube Anda ke Studio Produksi (studioproduksi.my.id), Anda menyetujui bahwa penggunaan integrasi YouTube API Services tunduk dan terikat pada YouTube Terms of Service. Anda dapat mencabut akses kapan saja melalui halaman YouTube di Studio Produksi atau melalui halaman Keamanan Akun Google.',
                    'links' => [
                        ['label' => 'YouTube Terms of Service', 'url' => 'https://www.youtube.com/t/terms'],
                        ['label' => 'Google Privacy Policy', 'url' => 'https://policies.google.com/privacy'],
                        ['label' => 'Cabut Akses di Google Account Permissions', 'url' => 'https://myaccount.google.com/permissions'],
                    ],
                ],
                [
                    'heading' => '4. Kredit & Pembayaran',
                    'body' => 'Kredit yang dibeli berlaku selamanya dan tidak hangus. Kegagalan pemrosesan pada layanan berbayar (Gambar Pro / Image-to-Video / Musik AI) otomatis mengembalikan kredit Anda ke saldo.',
                ],
            ],
        ]);
    }

    public function privacy(): Response
    {
        return Inertia::render('Legal/Page', [
            'kind' => 'privacy',
            'title' => 'Kebijakan Privasi / Privacy Policy',
            'sections' => [
                [
                    'heading' => '1. Data yang Dikumpulkan',
                    'body' => 'Studio Produksi (studioproduksi.my.id) menyimpan nama, alamat email Google, avatar profil, data proyek kreatif, metadata video/SEO, serta riwayat mutasi kredit untuk menjalankan layanan produksi konten.',
                ],
                [
                    'heading' => '2. Penggunaan Google User Data (Login, Google Drive & YouTube API Services)',
                    'body' => 'Aplikasi ini menggunakan YouTube API Services dan Google Drive API hanya setelah Anda memberikan persetujuan eksplisit melalui Google OAuth: (a) Google Sign-In (`openid`, `email`, `profile`) untuk autentikasi akun; (b) Google Drive (`drive.file`) hanya untuk mencadangkan dan memulihkan berkas audio/video milik Anda sendiri; (c) YouTube Data API v3 (`youtube.upload`, `youtube.readonly`, `youtube`) semata-mata untuk membaca daftar judul/ID channel Anda, mengunggah file video MP4, memasang thumbnail, mengatur judul/deskripsi/tag/jadwal tayang, serta mengelola playlist milik Anda atas instruksi Anda. Pengelolaan data Google tunduk pada Google Privacy Policy dan Google API Services User Data Policy (termasuk syarat Limited Use). Studio Produksi tidak menjual data Google Anda kepada pihak ketiga dan tidak menggunakannya untuk pelatihan model AI.',
                    'links' => [
                        ['label' => 'Google Privacy Policy', 'url' => 'https://policies.google.com/privacy'],
                        ['label' => 'YouTube Terms of Service', 'url' => 'https://www.youtube.com/t/terms'],
                        ['label' => 'Google API Services User Data Policy (Limited Use)', 'url' => 'https://developers.google.com/terms/api-services-user-data-policy'],
                    ],
                ],
                [
                    'heading' => '3. Perlindungan Kredensial & Pencabutan Akses (Revoke Access)',
                    'body' => 'Seluruh token OAuth Google Drive, YouTube, maupun API key pengguna disimpan terenkripsi menggunakan AES-256 (Laravel Crypt), tidak pernah dikirim ke browser, dan tidak dicatat dalam log. Anda dapat memutuskan koneksi Google Drive dari halaman Proyek Saya, memutuskan Channel YouTube dari halaman YouTube (`/youtube`), atau mencabut izin aplikasi kapan saja melalui halaman Google Security Settings. Saat koneksi diputus, token OAuth yang tersimpan langsung dihapus permanen dari database kami.',
                    'links' => [
                        ['label' => 'Google Security Settings (Revoke Access)', 'url' => 'https://myaccount.google.com/permissions'],
                    ],
                ],
                [
                    'heading' => '4. Retensi, Ekspor & Penghapusan Akun',
                    'body' => 'Anda berhak mengekspor salinan data proyek maupun menghapus akun kapan saja melalui pengaturan akun; seluruh token, aset, dan identitas akan dianonimkan atau dihapus permanen paling lambat 30 hari. Pertanyaan terkait privasi dapat dikirimkan ke pengelola layanan: cihuyasep54@gmail.com.',
                ],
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
            $user->driveConnection()->delete();
            $user->youtubePublishJobs()->delete();
            $user->youtubeChannels()->delete();
            $user->youtubeOauthConfig()->delete();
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
