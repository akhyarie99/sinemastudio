<?php

declare(strict_types=1);

namespace App\Http\Controllers;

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
use App\Models\VisualStyle;
use App\Models\Voice;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

final class CatalogController extends Controller
{
    public function index(): JsonResponse
    {
        $catalog = Cache::remember('api:catalog:v1', now()->addMinutes(10), static function (): array {
            return [
                'niches' => Niche::query()->where('is_active', true)->orderBy('sort')->get(),
                'motion_styles' => MotionStyle::query()->where('is_active', true)->orderBy('sort')->get(),
                'visual_styles' => VisualStyle::query()->where('is_active', true)->orderBy('sort')->get(),
                'voices' => Voice::query()->where('is_active', true)->orderBy('sort')->get(),
                'subtitle_styles' => SubtitleStyle::query()->orderBy('sort')->get(),
                'camera_effects' => CameraEffect::query()->get(),
                'overlay_effects' => OverlayEffect::query()->get(),
                'color_filters' => ColorFilter::query()->get(),
                'bgm_tracks' => BgmTrack::query()->get(),
                'languages' => Language::query()->where('is_active', true)->orderBy('sort')->get(),
                'ai_models' => AiModel::query()->where('is_active', true)->get(),
                'credit_packages' => CreditPackage::query()->where('is_active', true)->orderBy('sort')->get(),
                'faqs' => Faq::query()->where('is_active', true)->orderBy('sort')->get(),
                'announcements' => Announcement::query()
                    ->where('is_active', true)
                    ->orderByDesc('version')
                    ->get(),
                'site_settings' => [
                    'support_whatsapp_url' => SiteSetting::getValue('support_whatsapp_url'),
                    'tutorial_url' => SiteSetting::getValue('tutorial_url'),
                    'api_quota_guide' => SiteSetting::getValue('api_quota_guide'),
                    'custom_topup_rate_idr' => (int) ((SiteSetting::getValue('custom_topup_rate_idr', ['rate_idr' => 176])['rate_idr']) ?? 176),
                ],
            ];
        });

        return response()->json($catalog);
    }
}
