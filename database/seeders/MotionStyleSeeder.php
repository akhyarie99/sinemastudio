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
                'Tokoh lidi ekspresif yang bergerak aktif dengan latar keseharian bervariasi dan judul pemancing; cocok komedi, motivasi, keuangan.',
                'stickman',
                'Gunakan rig stickman berkepala putih yang sangat ekspresif dan aktif bergerak. Variasikan aksi (berjalan, berlari, menunjuk, berpikir, melambai, duduk) dan ekspresi (senang, kaget, bingung, serius, marah, datar jenaka) tiap adegan sesuai narasi.',
            ],
            [
                'stickman-purba',
                'Stickman Manusia Purba',
                'Zaman batu: gua, api, mamut',
                'Stickman berpakaian kulit hewan dengan gua batu, api unggun, tombak, obor, dan mamut; cocok untuk sejarah, petualangan & "zaman dulu vs sekarang".',
                'stickman_prehistoric',
                'Gunakan stickman purba berpakaian kulit hewan dengan aksi dinamis (berburu, berjalan menelusuri jejak, berlari, menunjuk, berpikir di api unggun), ekspresi beragam, properti tombak/obor, serta objek gua batu, api unggun, jejak kaki, dan mamut.',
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
            [
                'roblox-blocky',
                'Blocky 3D (Gaya Roblox)',
                'Avatar balok 3D viral Gen Z',
                'Karakter balok R6 berkepala kubus dengan aksi storytime, komedi, horor ringan, dan latar dunia game balok.',
                'roblox_blocky',
                'Gunakan karakter avatar balok gaya Roblox dengan variasi aksi (berjalan, berlari, melambai, menunjuk, duduk, berpikir), ekspresi tegas, dan properti game.',
            ],
            [
                'muslim-flat',
                'Muslim Flat (Tanpa Wajah)',
                'Dakwah adem, 100% tanpa wajah',
                'Tokoh ilustrasi flat berbusana Muslim (peci/koko & hijab pastel) tanpa mata, hidung, maupun mulut; cocok untuk kajian, sirah, & nasihat.',
                'muslim_flat',
                'Gunakan tokoh Muslim ilustrasi flat tanpa fitur wajah (wajah polos bersih). Gunakan variasi aksi tenang/ekspresif tubuh (berjalan, menunjuk, berpikir, duduk, melambai) dengan latar masjid, taman, ruang tamu, atau langit malam.',
            ],
            [
                'siluet-dark-psychology',
                'Siluet Dark Psychology',
                'Misteri, psikologi & stoikisme',
                'Tokoh siluet berkontras tinggi di atas latar kabut dramatis dan lampu sorot; cocok untuk topik psikologi gelap, filsafat, & misteri.',
                'dark_silhouette',
                'Gunakan tokoh siluet gelap berkontras tinggi dengan pose dramatis (berpikir, berjalan, menunjuk, berdiri serius) di latar malam atau kabut dramatis.',
            ],
            [
                'chibi-2d',
                'Chibi Kawaii 2D',
                'Kepala besar imut & edukatif',
                'Karakter chibi berkepala besar penuh ekspresi ceria untuk konten edukasi santai, fakta unik, dan sejarah ringan.',
                'chibi_2d',
                'Gunakan tokoh chibi berkepala besar imut dengan aksi dinamis (melambai, berlari, senang, kaget, berpikir) dan properti buku/lampu ide.',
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
