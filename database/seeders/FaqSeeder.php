<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Faq;
use Illuminate\Database\Seeder;

class FaqSeeder extends Seeder
{
    public function run(): void
    {
        $faqs = [
            // Fitur & Alur
            ['fitur', 'Bagaimana alur membuat video & musik di Studio Produksi?', 'Pilih **Niche**, masukkan topik untuk membuat **3 Angle**, pilih durasi video, lalu hasilkan **Naskah & Storyboard**. Setelah gambar dan Voice Over selesai digenerate massal, gabungkan menjadi MP4 langsung di **Studio Penggabungan**. Anda juga bisa membuat lagu & album video klip di **Studio Musik AI**.'],
            ['fitur', 'Apa perbedaan tab Konten Video AI dan Konten Motion?', '**Konten Video AI** berfokus pada video dokumenter/naratif berdurasi 1–30 menit berbasis gambar sinematik per shot. **Konten Motion** dirancang untuk animasi 2D cepat hingga 3 menit (Stickman, Kartun Flat, Whiteboard, dll.) yang cocok untuk Shorts, Reels, dan TikTok.'],
            ['fitur', 'Bagaimana cara menjaga wajah karakter tetap konsisten di semua adegan?', 'Gunakan panel **Kunci Karakter (DNA)** di halaman Storyboard. Isi detail nama, usia, ciri wajah, dan pakaian khas lalu klik **Terapkan DNA ke Semua Shot**.'],
            // APIKey & Kuota
            ['apikey', 'Mengapa saya perlu memasang API key Google Gemini dan Cloudflare sendiri?', 'Dengan memakai API key milik Anda sendiri, pembuatan **3 Angle, Naskah, Voice Over, dan Gambar FLUX Cloudflare** dapat berjalan dengan biaya **0 kredit** platform.'],
            ['apikey', 'Apakah API key saya aman di Studio Produksi?', 'Ya. Semua API key dienkripsi di server memakai enkripsi AES-256 Laravel (`Crypt`), tidak pernah dikirim kembali ke browser, dan hanya ditampilkan sebagai potongan hint tersamar (misalnya `AIza…XVwg`).'],
            ['apikey', 'Berapa banyak API key yang bisa saya simpan dan bagaimana cara kerjanya?', 'Anda dapat menyimpan hingga **10 API key Gemini** dan **10 API key Cloudflare**. Sistem merotasi key yang berstatus aktif secara otomatis dan memindahkan key ke mode jeda (*cooldown*) sementara saat terkena batas kuota harian atau 429.'],
            // Kredit & Render
            ['kredit', 'Kapan kredit dipakai dan fitur apa saja yang gratis?', 'Naskah, Voice Over Gemini, dan Gambar Cloudflare gratis (0 kredit). Kredit hanya dipakai untuk **Gambar Pro (1 kredit)**, **Image-to-Video (sesuai model)**, atau **Render MP4 ke-3 dan seterusnya** dalam satu hari (14 kredit).'],
            ['kredit', 'Bagaimana aturan kuota render gratis harian?', 'Setiap akun mendapat **2× render MP4 gratis setiap hari** yang otomatis direset pada pukul **00:00 WIB**. Render ke-3 pada hari yang sama memerlukan 14 kredit.'],
            ['kredit', 'Apakah kredit saya akan hangus jika tidak digunakan?', 'Tidak. Saldo kredit yang Anda miliki berlaku selamanya dan tidak pernah hangus.'],
            ['kredit', 'Bagaimana jika proses Image-to-Video atau Gambar Pro gagal di tengah jalan?', 'Jika pemrosesan provider gagal atau melebihi batas waktu, sistem secara otomatis mengembalikan kredit Anda (**refund otomatis**) dan mencatatnya di riwayat ledger kredit.'],
            // Akun & Akses
            ['akun', 'Bagaimana cara masuk dan berapa perangkat yang dapat digunakan?', 'Masuk menggunakan akun **Google** tanpa perlu mengingat password. Satu akun dapat aktif hingga **5 perangkat** secara bersamaan; login ke-6 akan mencabut sesi perangkat tertua.'],
            ['akun', 'Apakah saya bisa mengunggah gambar, video, atau audio milik sendiri?', 'Ya. Anda dapat mengunggah materi visual atau audio sendiri di setiap shot maupun langsung di **Studio Penggabungan** (Mode Akses Mandiri) tanpa menggunakan kredit generate.'],
            // Teknis & PWA
            ['teknis', 'Mengapa proses render MP4 dilakukan di browser perangkat saya?', 'Render di browser memakai **WebCodecs** menjaga biaya tetap rendah dan hasil langsung tersimpan ke perangkat Anda tanpa antre render server. Gunakan mode **Hemat RAM** jika perangkat terasa berat.'],
            ['teknis', 'Bagaimana cara memasang Sinema Studio sebagai aplikasi (PWA)?', 'Klik tombol **Install App** di header pada browser Chrome/Edge Android maupun desktop. Pada **iOS Safari**, buka menu **Bagikan (Share)** lalu pilih **Tambah ke Layar Utama (Add to Home Screen)**.'],
        ];

        foreach ($faqs as $index => [$topic, $question, $answerMd]) {
            Faq::query()->updateOrCreate(
                ['question' => $question],
                [
                    'topic' => $topic,
                    'answer_md' => $answerMd,
                    'sort' => $index + 1,
                    'is_active' => true,
                ]
            );
        }
    }
}
