<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\SiteSetting;
use Illuminate\Database\Seeder;

class SiteSettingSeeder extends Seeder
{
    public function run(): void
    {
        SiteSetting::query()->updateOrCreate(
            ['key' => 'support_whatsapp_url'],
            ['value' => ['url' => 'https://wa.me/6281200000000', 'label' => 'Live Support WhatsApp']]
        );

        SiteSetting::query()->updateOrCreate(
            ['key' => 'tutorial_url'],
            ['value' => ['url' => '#tutorial', 'video_url' => '']]
        );

        SiteSetting::query()->updateOrCreate(
            ['key' => 'api_quota_guide'],
            ['value' => [
                'gemini' => [
                    ['tier' => '1 API Key (Gratis)', 'estimate' => '± 1–2 video (10 menit/hari)', 'recommendation' => 'Cukup untuk mulai mencoba'],
                    ['tier' => '3–5 API Key', 'estimate' => '± 5–10 video/hari', 'recommendation' => 'Ideal untuk kreator rutin'],
                    ['tier' => '10 API Key', 'estimate' => '± 15–20 video/hari', 'recommendation' => 'Direkomendasikan untuk agensi'],
                ],
                'cloudflare' => [
                    ['tier' => '1 Akun Workers AI', 'estimate' => '± 100–150 gambar/hari', 'recommendation' => 'Cocok untuk 2–3 video pendek'],
                    ['tier' => '5–10 Akun', 'estimate' => 'Hingga 1.000+ gambar/hari', 'recommendation' => 'Produksi massal tanpa jeda lama'],
                ],
            ]]
        );
    }
}
