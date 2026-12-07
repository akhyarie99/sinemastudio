<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\BgmTrack;
use Illuminate\Database\Seeder;

class BgmTrackSeeder extends Seeder
{
    public function run(): void
    {
        $tracks = [
            ['nusantara-epik', 'Nusantara Epik', 'epik-sejarah', ['sejarah-peradaban', 'budaya-nusantara', 'biografi-tokoh'], 'bgm/nusantara-epik.mp3', 150, 'CC0 1.0 Universal (Sinema Studio Original)'],
            ['jejak-misteri', 'Jejak Misteri', 'misteri', ['misteri-investigasi'], 'bgm/jejak-misteri.mp3', 135, 'CC0 1.0 Universal (Sinema Studio Original)'],
            ['embun-hikmah', 'Embun Hikmah', 'tenang-religi', ['kisah-islami', 'nilai-kehidupan'], 'bgm/embun-hikmah.mp3', 160, 'CC0 1.0 Universal (Sinema Studio Original)'],
            ['pagi-cerah', 'Pagi Cerah', 'ceria', ['dongeng-anak', 'hewan-satwa'], 'bgm/pagi-cerah.mp3', 120, 'CC0 1.0 Universal (Sinema Studio Original)'],
            ['denyut-drama', 'Denyut Drama', 'dramatis', ['drama-dracin', 'biografi-tokoh'], 'bgm/denyut-drama.mp3', 145, 'CC0 1.0 Universal (Sinema Studio Original)'],
            ['cakrawala-kuantum', 'Cakrawala Kuantum', 'sains-futuristik', ['sains-modern'], 'bgm/cakrawala-kuantum.mp3', 140, 'CC0 1.0 Universal (Sinema Studio Original)'],
            ['kabut-senja', 'Kabut Senja', 'horor', ['horor-mistis'], 'bgm/kabut-senja.mp3', 130, 'CC0 1.0 Universal (Sinema Studio Original)'],
            ['langkah-juara', 'Langkah Juara', 'motivasi', ['psikologi-selfdev', 'bisnis-keuangan'], 'bgm/langkah-juara.mp3', 148, 'CC0 1.0 Universal (Sinema Studio Original)'],
            ['ruang-tenang-lofi', 'Ruang Tenang Lo-Fi', 'lofi', ['kesehatan-gaya-hidup', 'psikologi-selfdev'], 'bgm/ruang-tenang-lofi.mp3', 165, 'CC0 1.0 Universal (Sinema Studio Original)'],
            ['taman-dongeng', 'Taman Dongeng', 'cerita-anak', ['dongeng-anak'], 'bgm/taman-dongeng.mp3', 125, 'CC0 1.0 Universal (Sinema Studio Original)'],
            ['laporan-dunia', 'Laporan Dunia', 'berita', ['berita-geopolitik', 'bisnis-keuangan'], 'bgm/laporan-dunia.mp3', 138, 'CC0 1.0 Universal (Sinema Studio Original)'],
            ['arena-kemenangan', 'Arena Kemenangan', 'petualangan', ['olahraga-epik', 'hewan-satwa'], 'bgm/arena-kemenangan.mp3', 142, 'CC0 1.0 Universal (Sinema Studio Original)'],
        ];

        foreach ($tracks as [$slug, $name, $mood, $nicheSlugs, $filePath, $durationSec, $license]) {
            BgmTrack::query()->updateOrCreate(
                ['slug' => $slug],
                [
                    'name' => $name,
                    'mood' => $mood,
                    'niche_slugs' => $nicheSlugs,
                    'file_path' => $filePath,
                    'duration_sec' => $durationSec,
                    'license' => $license,
                ]
            );
        }
    }
}
