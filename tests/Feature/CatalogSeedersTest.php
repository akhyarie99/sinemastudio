<?php

declare(strict_types=1);

use App\Models\AiModel;
use App\Models\Announcement;
use App\Models\BgmTrack;
use App\Models\CameraEffect;
use App\Models\ColorFilter;
use App\Models\CreditPackage;
use App\Models\Faq;
use App\Models\Language;
use App\Models\MotionStyle;
use App\Models\Niche;
use App\Models\OverlayEffect;
use App\Models\SiteSetting;
use App\Models\SubtitleStyle;
use App\Models\User;
use App\Models\VisualStyle;
use App\Models\Voice;
use Database\Seeders\DatabaseSeeder;

it('seeds all catalog tables with expected counts and is idempotent', function () {
    $this->seed(DatabaseSeeder::class);
    $this->seed(DatabaseSeeder::class);

    expect(Niche::count())->toBe(16)
        ->and(MotionStyle::count())->toBe(11)
        ->and(VisualStyle::count())->toBe(20)
        ->and(Voice::count())->toBe(58)
        ->and(Voice::where('gender', 'female')->count())->toBe(29)
        ->and(Voice::where('gender', 'male')->count())->toBe(29)
        ->and(Voice::where('category', 'Cerita Anak')->count())->toBe(6)
        ->and(Voice::where('category', 'Bahasa Arab & Murottal')->count())->toBe(4)
        ->and(Voice::where('category', 'Bahasa Jawa (Dewasa & Anak)')->count())->toBe(6)
        ->and(Language::where('code', 'ar')->where('is_active', true)->exists())->toBeTrue()
        ->and(Language::where('code', 'jv')->where('is_active', true)->exists())->toBeTrue()
        ->and(SubtitleStyle::count())->toBe(15)
        ->and(CameraEffect::count())->toBe(8)
        ->and(OverlayEffect::count())->toBe(6)
        ->and(ColorFilter::count())->toBe(6)
        ->and(BgmTrack::count())->toBe(12)
        ->and(Language::count())->toBe(16)
        ->and(AiModel::count())->toBe(10)
        ->and(CreditPackage::count())->toBe(4)
        ->and(Faq::count())->toBe(14)
        ->and(Announcement::count())->toBe(1)
        ->and(SiteSetting::count())->toBe(3);

    // DemoSeeder must not seed users in testing environment
    expect(User::count())->toBe(0);
});
