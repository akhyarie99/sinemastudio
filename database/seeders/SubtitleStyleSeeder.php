<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\SubtitleStyle;
use Illuminate\Database\Seeder;

class SubtitleStyleSeeder extends Seeder
{
    public function run(): void
    {
        $styles = [
            [
                'klasik-emas',
                'Klasik Emas Sinematik',
                'Populer',
                'Kapsul gelap navy, bingkai emas, huruf kuning emas',
                ['fontFamily' => 'Plus Jakarta Sans', 'fontWeight' => 700, 'color' => '#FACC15', 'background' => 'rgba(15,23,42,0.88)', 'border' => '1.5px solid #D97706', 'borderRadius' => '9999px'],
                ['font' => 'Plus Jakarta Sans', 'weight' => '700', 'fill' => '#FACC15', 'stroke' => '#0F172A', 'box' => ['color' => 'rgba(15,23,42,0.88)', 'border' => '#D97706', 'radius' => 16, 'padding' => 14], 'shadow' => 'rgba(0,0,0,0.65)', 'uppercase' => false, 'highlightWord' => null],
            ],
            [
                'dokumenter-film',
                'Dokumenter Film',
                'Film/Docu',
                'Teks kuning tanpa kotak, bayangan hitam',
                ['fontFamily' => 'Inter', 'fontWeight' => 600, 'color' => '#FDE047', 'textShadow' => '0 2px 6px rgba(0,0,0,0.95)'],
                ['font' => 'Inter', 'weight' => '600', 'fill' => '#FDE047', 'stroke' => '#000000', 'box' => null, 'shadow' => 'rgba(0,0,0,0.95)', 'uppercase' => false, 'highlightWord' => null],
            ],
            [
                'viral-bold',
                'Viral Bold',
                'Shorts/Reels',
                'Huruf tebal putih, kata aktif hijau neon/kuning',
                ['fontFamily' => 'Montserrat', 'fontWeight' => 900, 'color' => '#FFFFFF', 'textTransform' => 'uppercase', 'textShadow' => '0 3px 0 #000000'],
                ['font' => 'Montserrat', 'weight' => '900', 'fill' => '#FFFFFF', 'stroke' => '#000000', 'box' => null, 'shadow' => 'rgba(0,0,0,0.9)', 'uppercase' => true, 'highlightWord' => '#A3E635'],
            ],
            [
                'kapsul-putih',
                'Kapsul Putih',
                'TikTok/IG',
                'Kapsul putih, teks hitam',
                ['fontFamily' => 'Inter', 'fontWeight' => 700, 'color' => '#0F172A', 'background' => '#FFFFFF', 'borderRadius' => '14px'],
                ['font' => 'Inter', 'weight' => '700', 'fill' => '#0F172A', 'stroke' => null, 'box' => ['color' => '#FFFFFF', 'radius' => 14, 'padding' => 12], 'shadow' => 'rgba(0,0,0,0.25)', 'uppercase' => false, 'highlightWord' => null],
            ],
            [
                'karaoke-cyan',
                'Karaoke Cyan',
                'Musik/Cerita',
                'Kapsul gelap, kata berjalan cyan',
                ['fontFamily' => 'Plus Jakarta Sans', 'fontWeight' => 700, 'color' => '#E2E8F0', 'background' => 'rgba(2,6,23,0.82)', 'borderRadius' => '12px'],
                ['font' => 'Plus Jakarta Sans', 'weight' => '700', 'fill' => '#E2E8F0', 'stroke' => '#020617', 'box' => ['color' => 'rgba(2,6,23,0.82)', 'radius' => 12, 'padding' => 12], 'shadow' => null, 'uppercase' => false, 'highlightWord' => '#22D3EE'],
            ],
            [
                'studio-clean',
                'Studio Clean',
                'YouTube HD',
                'Kotak hitam semi-transparan, teks putih',
                ['fontFamily' => 'Inter', 'fontWeight' => 600, 'color' => '#FFFFFF', 'background' => 'rgba(0,0,0,0.72)', 'borderRadius' => '8px'],
                ['font' => 'Inter', 'weight' => '600', 'fill' => '#FFFFFF', 'stroke' => null, 'box' => ['color' => 'rgba(0,0,0,0.72)', 'radius' => 8, 'padding' => 10], 'shadow' => null, 'uppercase' => false, 'highlightWord' => null],
            ],
            [
                'berita-investigasi',
                'Berita & Investigasi',
                null,
                'Bar dengan aksen merah-emas di kiri',
                ['fontFamily' => 'Inter', 'fontWeight' => 700, 'color' => '#F8FAFC', 'background' => 'rgba(15,23,42,0.9)', 'borderLeft' => '5px solid #DC2626'],
                ['font' => 'Inter', 'weight' => '700', 'fill' => '#F8FAFC', 'stroke' => null, 'box' => ['color' => 'rgba(15,23,42,0.9)', 'accentLeft' => '#DC2626', 'radius' => 4, 'padding' => 12], 'shadow' => null, 'uppercase' => false, 'highlightWord' => '#FBBF24'],
            ],
            [
                'komik-pop',
                'Komik Pop',
                'Seru/Anak',
                'Kuning cerah, outline merah & hitam',
                ['fontFamily' => 'Fredoka', 'fontWeight' => 800, 'color' => '#FACC15', 'textShadow' => '2px 2px 0 #DC2626, 4px 4px 0 #000000'],
                ['font' => 'Fredoka', 'weight' => '800', 'fill' => '#FACC15', 'stroke' => '#DC2626', 'box' => null, 'shadow' => '#000000', 'uppercase' => false, 'highlightWord' => null],
            ],
            [
                'cyber-magenta',
                'Cyberpunk Magenta',
                'Sci-Fi',
                'Kapsul ungu gelap, pendar neon pink',
                ['fontFamily' => 'Orbitron', 'fontWeight' => 700, 'color' => '#F472B6', 'background' => 'rgba(59,7,100,0.85)', 'border' => '1px solid #EC4899', 'borderRadius' => '10px'],
                ['font' => 'Orbitron', 'weight' => '700', 'fill' => '#F472B6', 'stroke' => '#3B0764', 'box' => ['color' => 'rgba(59,7,100,0.85)', 'border' => '#EC4899', 'radius' => 10, 'padding' => 12], 'shadow' => 'rgba(236,72,153,0.6)', 'uppercase' => true, 'highlightWord' => '#22D3EE'],
            ],
            [
                'serif-royal',
                'Serif Royal',
                'Sejarah/Kisah',
                'Serif elegan putih gading, bingkai emas tipis',
                ['fontFamily' => 'Playfair Display', 'fontWeight' => 700, 'color' => '#FEF3C7', 'background' => 'rgba(28,25,23,0.84)', 'border' => '1px solid #B45309', 'borderRadius' => '6px'],
                ['font' => 'Playfair Display', 'weight' => '700', 'fill' => '#FEF3C7', 'stroke' => '#1C1917', 'box' => ['color' => 'rgba(28,25,23,0.84)', 'border' => '#B45309', 'radius' => 6, 'padding' => 12], 'shadow' => 'rgba(0,0,0,0.7)', 'uppercase' => false, 'highlightWord' => null],
            ],
            [
                'retro-terminal',
                'Retro Terminal',
                'Misteri/Arsip',
                'Monospace hijau-amber',
                ['fontFamily' => 'JetBrains Mono', 'fontWeight' => 700, 'color' => '#4ADE80', 'background' => 'rgba(3,7,18,0.9)', 'borderRadius' => '4px'],
                ['font' => 'JetBrains Mono', 'weight' => '700', 'fill' => '#4ADE80', 'stroke' => null, 'box' => ['color' => 'rgba(3,7,18,0.9)', 'radius' => 4, 'padding' => 10], 'shadow' => null, 'uppercase' => false, 'highlightWord' => '#FBBF24'],
            ],
            [
                'horor-merah',
                'Horor Merah',
                'Horor/Misteri',
                'Teks merah darah, latar gelap',
                ['fontFamily' => 'Cinzel', 'fontWeight' => 800, 'color' => '#EF4444', 'background' => 'rgba(10,10,10,0.86)', 'textShadow' => '0 2px 10px rgba(220,38,38,0.6)'],
                ['font' => 'Cinzel', 'weight' => '800', 'fill' => '#EF4444', 'stroke' => '#000000', 'box' => ['color' => 'rgba(10,10,10,0.86)', 'radius' => 6, 'padding' => 12], 'shadow' => 'rgba(220,38,38,0.6)', 'uppercase' => false, 'highlightWord' => null],
            ],
            [
                'zamrud-islami',
                'Zamrud Islami & Alam',
                'Religi/Alam',
                'Kapsul hijau zamrud, bingkai emas halus',
                ['fontFamily' => 'Plus Jakarta Sans', 'fontWeight' => 700, 'color' => '#ECFDF5', 'background' => 'rgba(6,78,59,0.88)', 'border' => '1px solid #D97706', 'borderRadius' => '9999px'],
                ['font' => 'Plus Jakarta Sans', 'weight' => '700', 'fill' => '#ECFDF5', 'stroke' => '#064E3B', 'box' => ['color' => 'rgba(6,78,59,0.88)', 'border' => '#D97706', 'radius' => 18, 'padding' => 12], 'shadow' => 'rgba(0,0,0,0.45)', 'uppercase' => false, 'highlightWord' => '#FCD34D'],
            ],
            [
                'pastel-story',
                'Pastel Story',
                'Lifestyle/Vlog',
                'Kapsul krem-pastel',
                ['fontFamily' => 'Plus Jakarta Sans', 'fontWeight' => 600, 'color' => '#451A03', 'background' => 'rgba(254,243,199,0.92)', 'borderRadius' => '16px'],
                ['font' => 'Plus Jakarta Sans', 'weight' => '600', 'fill' => '#451A03', 'stroke' => null, 'box' => ['color' => 'rgba(254,243,199,0.92)', 'radius' => 16, 'padding' => 12], 'shadow' => null, 'uppercase' => false, 'highlightWord' => null],
            ],
            [
                'minimal-putih',
                'Minimalis Putih',
                'Bersih',
                'Teks putih dengan outline hitam halus',
                ['fontFamily' => 'Inter', 'fontWeight' => 700, 'color' => '#FFFFFF', 'textShadow' => '0 1px 4px rgba(0,0,0,0.9)'],
                ['font' => 'Inter', 'weight' => '700', 'fill' => '#FFFFFF', 'stroke' => '#111827', 'box' => null, 'shadow' => 'rgba(0,0,0,0.9)', 'uppercase' => false, 'highlightWord' => null],
            ],
        ];

        foreach ($styles as $index => [$slug, $name, $badge, $description, $css, $canvas]) {
            SubtitleStyle::query()->updateOrCreate(
                ['slug' => $slug],
                [
                    'name' => $name,
                    'badge' => $badge,
                    'description' => $description,
                    'css' => $css,
                    'canvas' => $canvas,
                    'sort' => $index + 1,
                ]
            );
        }
    }
}
