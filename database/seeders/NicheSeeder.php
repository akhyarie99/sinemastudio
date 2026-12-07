<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Niche;
use Illuminate\Database\Seeder;

class NicheSeeder extends Seeder
{
    public function run(): void
    {
        $niches = [
            [
                'sejarah-peradaban',
                'Sejarah & Peradaban',
                'Dokumenter kerajaan, peradaban dunia, peristiwa besar, dan misteri masa lampau.',
                'book-open',
                'Populer',
                ['Kejayaan Armada Laut Majapahit', 'Runtuhnya Kota Pompeii dalam Sehari'],
            ],
            [
                'misteri-investigasi',
                'Misteri & Investigasi',
                'Kasus belum terpecahkan, arsip rahasia, dan fenomena aneh yang dikisahkan investigatif.',
                'search',
                'Tinggi Retensi',
                ['Hilangnya Penerbangan MH370: Apa yang Kita Tahu', 'Misteri Menara Kembar yang Tak Pernah Diumumkan'],
            ],
            [
                'horor-mistis',
                'Cerita Horor & Mistis',
                'Kisah seram malam hari, urban legend Nusantara, dan kejutan di akhir cerita.',
                'moon',
                'Viral',
                ['Penunggu Jembatan Tua di Kaki Gunung', 'Kos-kosan Angker di Yogyakarta'],
            ],
            [
                'kisah-islami',
                'Kisah Islami & Hikmah',
                'Sejarah peradaban Islam, keteladanan para sahabat, dan renungan penyejuk hati.',
                'star',
                null,
                ['Perintah Iqra: Awal Peradaban Ilmu', 'Kisah Sahabat yang Menyentuh Hati'],
            ],
            [
                'sains-modern',
                'Edukasi & Sains Modern',
                'Antariksa, fisika, teknologi masa depan, dan fakta ilmiah yang dijelaskan sederhana.',
                'flask-conical',
                null,
                ['Mengapa Langit Berwarna Biru', 'Bagaimana Lubang Hitam Terbentuk'],
            ],
            [
                'psikologi-selfdev',
                'Psikologi & Pengembangan Diri',
                'Kebiasaan sukses, psikologi perilaku, ketenangan batin, dan produktivitas.',
                'lightbulb',
                null,
                ['Kenapa Kita Menunda Pekerjaan', '5 Kebiasaan Pagi yang Mengubah Hidup'],
            ],
            [
                'bisnis-keuangan',
                'Bisnis & Keuangan',
                'Studi kasus merek dunia, strategi pemasaran, ekonomi global, dan kisah pengusaha.',
                'trending-up',
                'High RPM',
                ['Rahasia Bangkitnya Indomie ke Dunia', 'Mengapa Startup Unicorn Bisa Bangkrut'],
            ],
            [
                'kesehatan-gaya-hidup',
                'Kesehatan & Gaya Hidup',
                'Nutrisi, tidur berkualitas, kebugaran, dan edukasi kesehatan berbasis sains.',
                'heart',
                null,
                ['Kenapa Kita Sering Terbangun Jam 3 Pagi', 'Manfaat Jalan Kaki 30 Menit'],
            ],
            [
                'berita-geopolitik',
                'Berita & Geopolitik',
                'Analisis kebijakan global, konflik antarnegara, ekonomi dunia, dan isu strategis.',
                'globe',
                'Trending',
                ['Mengapa Selat Malaka Begitu Strategis', 'Perebutan Laut Natuna dalam Peta Dunia'],
            ],
            [
                'biografi-tokoh',
                'Biografi Tokoh Dunia',
                'Perjalanan hidup, perjuangan, dan warisan tokoh paling berpengaruh.',
                'user',
                null,
                ['B.J. Habibie: Dari Parepare ke Dunia Dirgantara', 'Perjalanan Hidup Nikola Tesla'],
            ],
            [
                'drama-dracin',
                'Alur Drama & Drama Asia',
                'Narasi drama emosional penuh intrik, romansa, dan pembalikan nasib.',
                'film',
                'High RPM',
                ['Istri yang Dibuang Kembali Sebagai Pemilik Perusahaan', 'Pewaris Tersembunyi di Kedai Kopi'],
            ],
            [
                'dongeng-anak',
                'Dongeng & Animasi Anak',
                'Fabel, petualangan imajinatif, dan edukasi ramah anak dengan pesan moral.',
                'smile',
                null,
                ['Kancil dan Buaya yang Licik', 'Si Kura-Kura Pemberani'],
            ],
            [
                'budaya-nusantara',
                'Budaya & Spiritual Nusantara',
                'Kearifan lokal, mitologi Nusantara, filosofi Jawa, dan jejak leluhur Indonesia.',
                'sparkles',
                'Nusantara',
                ['Makna Filosofi Hanacaraka', 'Legenda Nyi Roro Kidul dan Pantai Selatan'],
            ],
            [
                'nilai-kehidupan',
                'Edukasi & Nilai Kehidupan',
                'Kisah penenang jiwa, refleksi kebijaksanaan, dan pelajaran moral lintas generasi.',
                'sun',
                null,
                ['Pelajaran dari Seorang Tukang Becak', 'Rahasia Hidup Tenang di Tengah Kesibukan'],
            ],
            [
                'hewan-satwa',
                'Hewan & Dunia Satwa',
                'Perilaku kucing dan anjing, fakta unik satwa liar, serta kisah menyentuh tentang hewan.',
                'paw-print',
                null,
                ['Kenapa Kucing Mengeong Pada Manusia', 'Kisah Setia Hachiko'],
            ],
            [
                'olahraga-epik',
                'Olahraga & Momen Epik',
                'Kisah comeback legendaris, analisis taktik sepak bola, dan perjuangan atlet dunia.',
                'trophy',
                null,
                ['Comeback Terbesar dalam Sejarah Liga Champions', 'Perjalanan Timnas Garuda ke Piala Asia'],
            ],
        ];

        foreach ($niches as $index => [$slug, $name, $description, $icon, $badge, $examples]) {
            $prompt = (string) config("studio.niche_prompts.{$slug}", '');
            $guardrail = (string) config("studio.niche_guardrails.{$slug}", '');
            $fullPrompt = trim($prompt.($guardrail !== '' ? ' '.$guardrail : ''));

            Niche::query()->updateOrCreate(
                ['slug' => $slug],
                [
                    'name' => $name,
                    'description' => $description,
                    'icon' => $icon,
                    'badge' => $badge,
                    'sort' => $index + 1,
                    'is_active' => true,
                    'example_topics' => $examples,
                    'system_prompt' => $fullPrompt,
                ]
            );
        }
    }
}
