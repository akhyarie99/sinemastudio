<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Announcement;
use Illuminate\Database\Seeder;

class AnnouncementSeeder extends Seeder
{
    public function run(): void
    {
        Announcement::query()->updateOrCreate(
            ['version' => 1],
            [
                'title' => 'Selamat Datang di Studio Produksi v1.0',
                'body_md' => "Mulai produksi video YouTube sinematik dan Konten Motion langsung dari browser Anda.\n\n- **4 Kredit Gratis** otomatis diberikan untuk pengguna baru.\n- Pasang hingga **10 API key Gemini & Cloudflare** dengan rotasi otomatis.\n- Dapatkan **2× Render MP4 Gratis setiap hari** (reset 00:00 WIB).",
                'cta' => ['label' => 'Pasang API Key Sekarang', 'action' => 'open_gemini_keys'],
                'is_active' => true,
                'published_at' => now(),
            ]
        );
    }
}
