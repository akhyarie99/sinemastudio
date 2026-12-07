<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\MotionStyle;
use Illuminate\Database\Seeder;

class MotionStyleSeeder extends Seeder
{
    public function run(): void
    {
        $styles = [
            [
                'kartun-flat',
                'Kartun Flat',
                'Ilustrasi pastel bergaris tepi',
                'Tokoh kartun dan benda hidup memerankan isi naskah; ramah untuk semua topik.',
                'flat',
                'Gunakan palet pastel bersih, tokoh kartun bergaris tepi rapi, benda bergerak ekspresif, transisi ringan.',
            ],
            [
                'whiteboard-sketch',
                'Whiteboard Sketch',
                'Papan kapur/putih digambar tangan',
                'Gambar arsiran dimunculkan satu per satu, kata kunci berwarna; cocok edukasi, sejarah, kesehatan.',
                'whiteboard',
                'Susun adegan seperti papan tulis edukatif dengan gambar sketsa garis hitam dan sorotan kata kunci berwarna.',
            ],
            [
                'stickman',
                'Stickman',
                'Komik harian, judul besar',
                'Tokoh lidi berekspresi datar yang lucu dengan latar keseharian dan judul pemancing; cocok komedi, motivasi, keuangan.',
                'stickman',
                'Gunakan rig stickman berkepala putih, ekspresi datar jenaka, judul besar pemancing perhatian di atas adegan.',
            ],
            [
                'stickman-purba',
                'Stickman Manusia Purba',
                'Zaman batu: gua, api, mamut',
                'Stickman berpakaian kulit hewan dengan gua, api unggun, dan mamut; lucu untuk sejarah & "zaman dulu vs sekarang".',
                'stickman_prehistoric',
                'Gunakan stickman purba dengan atribut kulit hewan, gua batu, api unggun, dan elemen prasejarah.',
            ],
            [
                'paper-cut',
                'Paper Cut',
                'Kolase potongan kertas berlapis',
                'Semua tampak seperti potongan karton berlapis dengan bayangan dan gerak stop-motion; cocok dongeng & dokumenter.',
                'papercut',
                'Susun lapisan latar dan objek seperti diorama potongan kertas berbayang dengan ritme stop-motion 12 fps.',
            ],
            [
                'peta-sejarah',
                'Peta Sejarah',
                'Peta kuno, rute, wilayah meluas',
                'Kamera terbang di atas peta perkamen, wilayah menyala, rute pasukan/kapal, pita tahun.',
                'map',
                'Gunakan latar perkamen historis, animasi pergerakan rute dan wilayah, serta penanda tahun kronologis.',
            ],
            [
                'kinetic-typography',
                'Kinetic Typography',
                'Kata-kata bergerak mengikuti suara',
                'Teks besar muncul kata demi kata sesuai suara; kata kunci beda font, warna, garis bawah.',
                'kinetic',
                'Fokus pada tipografi besar dinamis yang menekankan kata kunci emosional dan ritme bicara narator.',
            ],
        ];

        foreach ($styles as $index => [$slug, $name, $tagline, $description, $renderer, $directorPrompt]) {
            MotionStyle::query()->updateOrCreate(
                ['slug' => $slug],
                [
                    'name' => $name,
                    'tagline' => $tagline,
                    'description' => $description,
                    'sample_image_path' => null,
                    'renderer' => $renderer,
                    'director_prompt' => $directorPrompt,
                    'is_active' => true,
                    'sort' => $index + 1,
                ]
            );
        }
    }
}
