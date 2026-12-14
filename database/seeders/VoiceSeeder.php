<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Voice;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;

class VoiceSeeder extends Seeder
{
    public function run(): void
    {
        // TODO(verify): Konfirmasi daftar nama suara prebuilt Gemini TTS terbaru dan gender aktualnya.
        $voices = [
            // Wanita (15)
            ['ani', 'Ani', 'Ceria & Lincah', 'Gaya Hidup & Kuliner', 'female', 'Zephyr', 'cheerful, vibrant, bubbly, enthusiastic modern lifestyle host'],
            ['nadia', 'Nadia', 'Hangat & Empatik', 'Storytelling & Inspirasi', 'female', 'Kore', 'warm, empathetic, gentle storyteller'],
            ['ayu', 'Ayu', 'Tenang & Elegan', 'Kesehatan & Biografi', 'female', 'Leda', 'calm, elegant, reassuring'],
            ['sinta', 'Sinta', 'Cerdas & Terstruktur', 'Edukasi & Sains', 'female', 'Aoede', 'clear, intelligent, structured explainer'],
            ['laras', 'Laras', 'Halus & Dongeng', 'Dongeng & Anak', 'female', 'Callirrhoe', 'soft, fairy-tale narrator, playful pauses'],
            ['rani', 'Rani', 'Tegas & Profesional', 'Bisnis & Analisis', 'female', 'Autonoe', 'firm, professional, confident analyst'],
            ['dina', 'Dina', 'Cepat & Antusias', 'Shorts, Reels & TikTok', 'female', 'Despina', 'fast-paced, energetic, punchy'],
            ['maya', 'Maya', 'Intrik & Misteri', 'Misteri & True Crime', 'female', 'Erinome', 'low, suspenseful, investigative'],
            ['putri', 'Putri', 'Lembut & Syahdu', 'Kisah Islami & Motivasi', 'female', 'Laomedeia', 'gentle, serene, reflective'],
            ['citra', 'Citra', 'Segar & Ramah', 'Wisata & Budaya', 'female', 'Achernar', 'fresh, friendly, travel host'],
            ['tari', 'Tari', 'Emosional & Menyentuh', 'Drama & Kisah Nyata', 'female', 'Gacrux', 'emotional, heartfelt, dramatic'],
            ['wulan', 'Wulan', 'Dokumenter Klasik', 'Sejarah & Dokumenter', 'female', 'Pulcherrima', 'classic documentary narration, measured pace'],
            ['intan', 'Intan', 'Elegan & Modern', 'Kecantikan & Fashion', 'female', 'Vindemiatrix', 'elegant, modern, polished'],
            ['nisa', 'Nisa', 'Ramah & Informatif', 'Kesehatan & Parenting', 'female', 'Sulafat', 'friendly, informative, caring'],
            ['sari', 'Sari', 'Kritis & Menarik', 'Review & Fakta Unik', 'female', 'Sadachbia', 'curious, critical, engaging'],
            // Pria (15)
            ['bima', 'Bima', 'Berwibawa & Dalam', 'Dokumenter & Sejarah', 'male', 'Charon', 'deep, authoritative documentary voice'],
            ['raka', 'Raka', 'Dramatis & Bertenaga', 'Storytelling Epik', 'male', 'Fenrir', 'dramatic, powerful, epic trailer feel'],
            ['dimas', 'Dimas', 'Santai & Modern', 'Edukasi & YouTube', 'male', 'Puck', 'casual, upbeat, modern youtuber'],
            ['arif', 'Arif', 'Bijaksana & Teduh', 'Islami & Refleksi', 'male', 'Orus', 'wise, soothing, contemplative'],
            ['surya', 'Surya', 'Gelap & Misterius', 'Horor & Misteri', 'male', 'Umbriel', 'dark, slow, mysterious whisper'],
            ['fajar', 'Fajar', 'Jelas & Profesional', 'Berita & Finansial', 'male', 'Algieba', 'clear, neutral news anchor'],
            ['bagas', 'Bagas', 'Investigatif & Tajam', 'Fakta & Investigasi', 'male', 'Algenib', 'sharp, investigative, direct'],
            ['rehan', 'Rehan', 'Enerjik & Viral', 'Shorts & TikTok', 'male', 'Enceladus', 'high-energy, viral short-form'],
            ['hendra', 'Hendra', 'Mentor Bisnis', 'Bisnis & Pengembangan Diri', 'male', 'Iapetus', 'mentor-like, confident, motivating'],
            ['galih', 'Galih', 'Futuristik & Cerdas', 'Teknologi & Sains', 'male', 'Rasalgethi', 'smart, futuristic, precise'],
            ['tama', 'Tama', 'Petualang & Hangat', 'Alam & Petualangan', 'male', 'Alnilam', 'adventurous, warm, outdoorsy'],
            ['satria', 'Satria', 'Tegas & Patriotik', 'Militer & Biografi', 'male', 'Schedar', 'firm, patriotic, disciplined'],
            ['yoga', 'Yoga', 'Kalem & Podcast', 'Podcast & Obrolan', 'male', 'Achird', 'relaxed conversational podcast host'],
            ['bayu', 'Bayu', 'Komentator Seru', 'Olahraga & Fakta Seru', 'male', 'Zubenelgenubi', 'lively sports commentator'],
            ['ilham', 'Ilham', 'Puitis & Mendalam', 'Kisah Hidup & Drama', 'male', 'Sadaltager', 'poetic, deep, introspective'],
            // Anak-Anak & Cerita Anak (6)
            ['lulu', 'Lulu (Anak Perempuan)', 'Ceria & Polos (5-7 Thn)', 'Cerita Anak', 'female', 'Leda', 'bright, cheerful, high-pitched, playful young Indonesian little girl storytelling voice, innocent and joyful energy'],
            ['kiko', 'Kiko (Anak Laki-laki)', 'Lincah & Penasaran (6-8 Thn)', 'Cerita Anak', 'male', 'Puck', 'playful, curious, bright, energetic young Indonesian little boy voice, lively animated cartoon tone'],
            ['mimi', 'Mimi (Balita / Chibi)', 'Imut & Menggemaskan (4-6 Thn)', 'Cerita Anak', 'female', 'Zephyr', 'cute, sweet, very light high-pitched child-like fairy tale character voice, warm gentle cheerful cadence'],
            ['zidan', 'Zidan (Anak Sholeh)', 'Sopan & Semangat (7-9 Thn)', 'Cerita Anak', 'male', 'Fenrir', 'polite, bright, enthusiastic young boy voice telling Islamic children stories and daily good manners'],
            ['rara', 'Rara (Pendongeng Kecil)', 'Ekspresif & Imajinatif (8-10 Thn)', 'Cerita Anak', 'female', 'Callirrhoe', 'expressive, bright, animated young storyteller voice with gentle playful pauses for bedtime fables and kids tales'],
            ['bobi', 'Bobi (Bocah Komedi)', 'Lucu & Heboh (8-10 Thn)', 'Cerita Anak', 'male', 'Sadachbia', 'quirky, bubbly, upbeat playful young cartoon kid voice with fun comedic exaggeration'],
            // Karakter Tambahan Variatif (12)
            ['ustadz-farhan', 'Ustadz Farhan', 'Dai Muda Sejuk & Tegas', 'Islami & Kajian', 'male', 'Orus', 'calm, heartfelt, serene young Islamic preacher voice, warm articulate Indonesian cadence'],
            ['ustadzah-salma', 'Ustadzah Salma', 'Muslimah Teduh & Lembut', 'Islami & Parenting', 'female', 'Laomedeia', 'soft, graceful, reassuring Indonesian Muslimah speaker with comforting spiritual warmth'],
            ['kakek-darma', 'Kakek Darma', 'Sesepuh Bijaksana & Hangat', 'Dongeng & Petuah', 'male', 'Charon', 'warm, slightly weathered, wise elderly grandfather storyteller voice, slow comforting folk-tale pace'],
            ['nenek-ratna', 'Nenek Ratna', 'Nenek Penyayang & Teduh', 'Dongeng & Keluarga', 'female', 'Gacrux', 'loving, gentle, nostalgic elderly grandmother voice reading heartwarming family legends'],
            ['bu-kartini', 'Bu Kartini', 'Guru TK / SD Penyabar', 'Edukasi Anak & PAUD', 'female', 'Achernar', 'warm, ultra-clear, patient kindergarten teacher voice with encouraging melodic intonation'],
            ['bang-jojo', 'Bang Jojo', 'Komika & Reaksi Nyeleneh', 'Komedi & Hiburan', 'male', 'Zubenelgenubi', 'witty, sarcastic, comedic Indonesian stand-up narrator with snappy punchy timing'],
            ['tito', 'Tito', 'Host Gaming & Roblox', 'Gaming & Blocky 3D', 'male', 'Enceladus', 'fast-paced, hyped, expressive Gen-Z gaming creator voice for Roblox and short clips'],
            ['klara', 'Klara', 'Dubber Anime & Chibi', 'Anime & Fun Facts', 'female', 'Aoede', 'bright, spirited, expressive young anime-style female narrator with crisp joyful energy'],
            ['damar', 'Damar', 'Psikologi Gelap & Stoik', 'Dark Psychology & Misteri', 'male', 'Umbriel', 'low, calm, slow, hypnotic dark-psychology narrator with dramatic pauses'],
            ['dokter-vira', 'Dokter Vira', 'Edukator Kesehatan Jelas', 'Kesehatan & Sains', 'female', 'Sulafat', 'trustworthy, clear, empathetic Indonesian medical doctor explaining health tips simply'],
            ['prof-ardi', 'Prof. Ardi', 'Dosen Sains & Sejarah', 'Edukasi & Dokumenter', 'male', 'Rasalgethi', 'intellectual, calm, structured university professor breaking down complex history and science'],
            ['bella', 'Bella', 'Presenter Lifestyle Modern', 'Review & Kecantikan', 'female', 'Vindemiatrix', 'chic, polished, friendly modern presenter for beauty, lifestyle, and brand storytelling'],
            // Bahasa Arab & Murottal (4)
            ['syaikh-tariq', 'Syaikh Tariq (Arab Fasih & Murottal)', 'Khusyuk, Murottal & Hikmah Arab', 'Bahasa Arab & Murottal', 'male', 'Orus', 'deep, measured, fluent Classical Arabic Fusha and reverent murottal-style narrator with crisp articulation'],
            ['ustadzah-maryam', 'Ustadzah Maryam (Bahasa Arab & Doa)', 'Lembut, Fasih & Edukasi Arab', 'Bahasa Arab & Murottal', 'female', 'Laomedeia', 'gentle, serene, fluent Arabic Fusha female narrator ideal for daily prayers, Islamic stories, and family guidance'],
            ['faisal-ar', 'Faisal (Dokumenter & Berita Arab)', 'Tegas & Jelas (Arab Fusha)', 'Bahasa Arab & Murottal', 'male', 'Charon', 'authoritative, clear, broadcast-grade Arabic Fusha narrator for history and documentary storytelling'],
            ['yasmin-ar', 'Yasmin (Kisah & Doa Anak Arab)', 'Ceria & Fasih (Arab Anak/Ibu)', 'Bahasa Arab & Murottal', 'female', 'Callirrhoe', 'bright, clear, warm Arabic Fusha female storyteller for kids prayers, morals, and bilingual Indo-Arabic tales'],
            // Bahasa Jawa: Dewasa & Anak-Anak (6)
            ['mas-bagas-jv', 'Mas Bagas (Jawa Dewasa Pria)', 'Santai, Ngoko/Krama & Komunikatif', 'Bahasa Jawa (Dewasa & Anak)', 'male', 'Puck', 'warm, expressive Javanese Indonesian adult male narrator, natural Javanese Ngoko and Krama tone for storytelling, vlogs, and daily wisdom'],
            ['pakdhe-wiro-jv', 'Pakdhe Wiro (Jawa Sepuh / Wayang)', 'Berwibawa, Teduh & Petuah Krama', 'Bahasa Jawa (Dewasa & Anak)', 'male', 'Charon', 'deep, wise, calm elderly Javanese male storyteller voice, dignified Krama Inggil cadence for wayang legends, history, and moral advice'],
            ['mbak-sekar-jv', 'Mbak Sekar (Jawa Dewasa Wanita)', 'Lembut, Anggun & Storytelling', 'Bahasa Jawa (Dewasa & Anak)', 'female', 'Kore', 'gentle, warm, graceful Javanese adult female storyteller voice, soothing natural Javanese intonation for family tales, drama, and culture'],
            ['budhe-ratri-jv', 'Budhe Ratri (Jawa Krama & Keluarga)', 'Sabar, Teduh & Keibuan', 'Bahasa Jawa (Dewasa & Anak)', 'female', 'Laomedeia', 'serene, caring, comforting Javanese motherly voice with smooth Krama Madya articulation for wisdom, prayers, and family guidance'],
            ['tole-dimas-jv', 'Tole Dimas (Anak Laki-laki Jawa)', 'Ceria, Polos & Lincah (6-9 Thn)', 'Bahasa Jawa (Dewasa & Anak)', 'male', 'Fenrir', 'bright, playful, cheerful young Javanese boy voice, expressive and natural for Javanese kids fables, dongeng bocah, and educational stories'],
            ['genduk-sari-jv', 'Genduk Sari (Anak Perempuan Jawa)', 'Manis, Ramah & Mendongeng (6-9 Thn)', 'Bahasa Jawa (Dewasa & Anak)', 'female', 'Leda', 'sweet, cheerful, clear young Javanese little girl voice with playful warm intonation for children tales and Javanese family stories'],
        ];

        foreach ($voices as $index => [$slug, $displayName, $persona, $category, $gender, $providerVoice, $stylePrompt]) {
            Voice::query()->updateOrCreate(
                ['slug' => $slug],
                [
                    'display_name' => $displayName,
                    'persona' => $persona,
                    'category' => $category,
                    'gender' => $gender,
                    'provider' => 'gemini',
                    'provider_voice' => $providerVoice,
                    'style_prompt' => $stylePrompt,
                    'sample_audio_path' => null,
                    'is_active' => true,
                    'sort' => $index + 1,
                ]
            );
        }

        Cache::forget('api:catalog:v1');
    }
}
