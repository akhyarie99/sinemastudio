<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\AiModelKind;
use App\Models\AiModel;
use Illuminate\Database\Seeder;

class AiModelSeeder extends Seeder
{
    public function run(): void
    {
        // TODO(verify): Verifikasi nama model Gemini terbaru & tarif kredit Image-to-Video terhadap biaya provider aktual (margin >= 30%).
        $models = [
            [
                'slug' => 'gemini-flash-text',
                'kind' => AiModelKind::Text,
                'provider' => 'gemini',
                'provider_model' => 'gemini-3-flash-preview',
                'label' => 'Gemini 3 Flash Preview (Teks & Naskah)',
                'note' => 'Gratis memakai API key Google Anda',
                'credit_cost' => 0,
                'duration_sec' => null,
                'is_default' => true,
                'params' => ['temperature' => 0.7],
            ],
            [
                'slug' => 'gemini-flash-tts',
                'kind' => AiModelKind::Tts,
                'provider' => 'gemini',
                'provider_model' => 'gemini-2.5-flash-preview-tts',
                'label' => 'Gemini Flash TTS (Voice Over)',
                'note' => 'Gratis memakai API key Google Anda',
                'credit_cost' => 0,
                'duration_sec' => null,
                'is_default' => true,
                'params' => ['sample_rate' => 24000],
            ],
            [
                'slug' => 'flux-1-schnell-cf',
                'kind' => AiModelKind::Image,
                'provider' => 'cloudflare',
                'provider_model' => '@cf/black-forest-labs/flux-1-schnell',
                'label' => 'FLUX.1 Schnell (Cloudflare Gratis)',
                'note' => 'Gratis memakai API key Cloudflare Anda',
                'credit_cost' => 0,
                'duration_sec' => null,
                'is_default' => true,
                'params' => ['steps' => 4],
            ],
            [
                'slug' => 'z-image-pro',
                'kind' => AiModelKind::Image,
                'provider' => 'kie',
                'provider_model' => 'z-image',
                'label' => 'Z-Image Pro',
                'note' => 'Kualitas tinggi & mendukung foto referensi karakter',
                'credit_cost' => (int) config('studio.credits.image_pro_cost', 1),
                'duration_sec' => null,
                'is_default' => false,
                'params' => [],
            ],
            [
                'slug' => 'bytedance-v1-pro-fast',
                'kind' => AiModelKind::Video,
                'provider' => 'kie',
                'provider_model' => 'bytedance-v1-pro-fast',
                'label' => 'ByteDance V1 Pro Fast',
                'note' => 'Render cepat 5 dtk',
                'credit_cost' => 16,
                'duration_sec' => 5,
                'is_default' => true,
                'params' => [],
            ],
            [
                'slug' => 'grok-imagine',
                'kind' => AiModelKind::Video,
                'provider' => 'kie',
                'provider_model' => 'grok-imagine',
                'label' => 'Grok Imagine',
                'note' => 'Mulus & tajam',
                'credit_cost' => 18,
                'duration_sec' => 5,
                'is_default' => false,
                'params' => [],
            ],
            [
                'slug' => 'minimax-h3',
                'kind' => AiModelKind::Video,
                'provider' => 'kie',
                'provider_model' => 'minimax-h3',
                'label' => 'MiniMax H3',
                'note' => 'Resolusi 768p',
                'credit_cost' => 20,
                'duration_sec' => 5,
                'is_default' => false,
                'params' => [],
            ],
            [
                'slug' => 'pixverse-v6',
                'kind' => AiModelKind::Video,
                'provider' => 'kie',
                'provider_model' => 'pixverse-v6',
                'label' => 'Pixverse V6',
                'note' => 'Sinema HD',
                'credit_cost' => 29,
                'duration_sec' => 5,
                'is_default' => false,
                'params' => [],
            ],
            [
                'slug' => 'minimax-hailuo',
                'kind' => AiModelKind::Video,
                'provider' => 'kie',
                'provider_model' => 'minimax-hailuo',
                'label' => 'MiniMax Hailuo',
                'note' => 'Ultra sinematik',
                'credit_cost' => 56,
                'duration_sec' => 5,
                'is_default' => false,
                'params' => [],
            ],
            [
                'slug' => 'kling-2-6-pro',
                'kind' => AiModelKind::Video,
                'provider' => 'kie',
                'provider_model' => 'kling-2-6-pro',
                'label' => 'Kling 2.6 Pro',
                'note' => 'Karakter hidup',
                'credit_cost' => 56,
                'duration_sec' => 5,
                'is_default' => false,
                'params' => [],
            ],
        ];

        foreach ($models as $model) {
            AiModel::query()->updateOrCreate(
                ['slug' => $model['slug']],
                array_merge($model, ['is_active' => true])
            );
        }
    }
}
