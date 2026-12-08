<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\VisualStyle;
use Illuminate\Database\Seeder;

class VisualStyleSeeder extends Seeder
{
    public function run(): void
    {
        $styles = [
            ['sinematik-realistis', 'Sinematik Realistis', 'film', 'Tampilan film dokumenter 35mm dengan pencahayaan dramatis dan detail realistis.', 'documentary cinematic photograph, 35mm film look, dramatic lighting, sharp realistic detail, wide cinematic composition'],
            ['stickman-putih', 'Stickman Putih (2D)', 'user', 'Ilustrasi 2D minimal dengan tokoh stickman berkepala putih.', 'flat 2D illustration, white-headed stickman characters, minimal clean background, simple shapes'],
            ['stickman-purba', 'Stickman Manusia Purba', 'flame', 'Gaya lukisan dinding gua purba bernuansa tanah dan oker.', 'cave wall painting style, stickman figures and ochre handprints, prehistoric textures, earthy palette'],
            ['sketsa-pensil', 'Sketsa Tangan (Pensil & Arang)', 'pen-tool', 'Sketsa pensil grafit dan arang bertekstur kertas.', 'hand-drawn graphite and charcoal sketch on textured paper, cross-hatching'],
            ['anime-2d', 'Anime Jepang 2D', 'sparkles', 'Gaya anime 2D bersih dengan cel shading dan latar lukisan.', 'Japanese anime 2D, crisp cel shading, painted cinematic backgrounds'],
            ['animasi-3d', 'Animasi 3D Stylized', 'box', 'Animasi CGI 3D ekspresif bergaya film keluarga modern.', 'stylized 3D CGI animation, soft global illumination, expressive characters, family-film look'],
            ['clay-3d', 'Clay 3D / Plastisin', 'layers', 'Diorama tanah liat buatan tangan bergaya stop-motion.', 'claymation diorama, handmade plasticine textures, stop-motion feel, fingerprint details'],
            ['kolase-kertas', 'Kolase & Potongan Kertas', 'scissors', 'Kotak bayangan potongan kertas berlapis dengan kedalaman lembut.', 'layered papercraft shadowbox, cut paper depth, soft drop shadows'],
            ['komik-webtoon', 'Komik / Webtoon', 'book', 'Komik digital dengan garis tinta tegas dan warna cerah.', 'digital comic webtoon, bold ink lines, vivid colors, dramatic lighting'],
            ['lukisan-minyak', 'Lukisan Cat Minyak', 'palette', 'Lukisan cat minyak klasik di atas kanvas bertekstur tebal.', 'classic oil painting on canvas, thick impasto brushstrokes, museum lighting'],
            ['cat-air-dongeng', 'Cat Air Buku Dongeng', 'feather', 'Ilustrasi cat air lembut pastel ala buku cerita anak.', 'soft watercolor storybook illustration, pastel gradients, delicate ink outlines'],
            ['flat-vector', 'Flat Vector Infografis', 'shapes', 'Gaya vektor datar modern yang bersih untuk penjelasan visual.', 'modern flat vector infographic style, clean shapes, limited palette, explainer look'],
            ['horor-gelap', 'Horor Gelap & Misteri', 'moon', 'Nuansa gelap berkabut dengan pencahayaan kontras mencekam.', 'dark moody cinematic horror, heavy fog, chiaroscuro, eerie atmosphere'],
            ['arsip-vintage', 'Arsip Film Vintage', 'camera', 'Foto arsip film lawas dengan grain organik bernuansa sepia.', 'vintage archival film photograph, organic grain, sepia and dusty tones'],
            ['pixel-art', 'Pixel Art Retro 16-Bit', 'grid', 'Seni piksel retro 16-bit bergaya adegan gim klasik.', 'retro 16-bit pixel art, limited palette, game-scene composition'],
            ['futuristik-neon', 'Futuristik Sci-Fi Neon', 'zap', 'Estetika fiksi ilmiah futuristik dengan cahaya neon cyan dan magenta.', 'futuristic sci-fi cinematic, cyan and magenta neon lighting, high-tech aesthetic'],
            ['roblox-blocky', 'Blocky 3D (Gaya Roblox)', 'box', 'Karakter balok 3D R6/R15 khas dunia game sandbox untuk storytime, komedi, dan cerita viral Gen Z.', '3D Roblox R6 blocky game character render in detailed Blender Eevee 3D environment, layered blocky hair, smooth beveled toy plastic shading, dramatic volumetric flashlight beam and cast shadows, moody storytelling lighting'],
            ['muslim-flat-tanpa-wajah', 'Muslim Flat Tanpa Wajah', 'moon', 'Ilustrasi flat vector Islami yang bersih dengan tokoh 100% tanpa mata, hidung, dan mulut (faceless) untuk dakwah & kisah hikmah.', 'minimalist Islamic flat vector illustration, characters strictly faceless with completely blank smooth head without any eyes nose or mouth, modest hijab and peci attire, warm peaceful mosque ambiance'],
            ['siluet-dark-psychology', 'Siluet Dark Psychology', 'eye-off', 'Siluet misterius berkontras tinggi di atas kabut gelap dramatis — populer untuk topik psikologi gelap & stoikisme.', 'high contrast dark silhouette character against moody fog and dramatic rim lighting, mysterious psychological thriller aesthetic, minimal noir palette'],
            ['chibi-anime-pastel', 'Chibi Anime Pastel', 'smile', 'Karakter chibi berkepala besar yang imut dan ekspresif dengan palet pastel cerah untuk fun fact & sejarah ringan.', 'cute 2D chibi anime character with oversized head proportions, clean pastel cel shading, cheerful storybook atmosphere'],
        ];

        foreach ($styles as $index => [$slug, $name, $icon, $description, $promptSuffix]) {
            VisualStyle::query()->updateOrCreate(
                ['slug' => $slug],
                [
                    'name' => $name,
                    'icon' => $icon,
                    'description' => $description,
                    'prompt_suffix' => $promptSuffix,
                    'thumbnail_suffix' => $promptSuffix.', bold composition, high contrast, large subject, space for headline',
                    'is_active' => true,
                    'sort' => $index + 1,
                ]
            );
        }
    }
}
