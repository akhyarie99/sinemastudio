<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            NicheSeeder::class,
            MotionStyleSeeder::class,
            VisualStyleSeeder::class,
            VoiceSeeder::class,
            SubtitleStyleSeeder::class,
            CameraEffectSeeder::class,
            OverlayEffectSeeder::class,
            ColorFilterSeeder::class,
            BgmTrackSeeder::class,
            LanguageSeeder::class,
            AiModelSeeder::class,
            CreditPackageSeeder::class,
            FaqSeeder::class,
            AnnouncementSeeder::class,
            SiteSettingSeeder::class,
        ]);

        if (app()->environment('local')) {
            $this->call(DemoSeeder::class);
        }
    }
}
