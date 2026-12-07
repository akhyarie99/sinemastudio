<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Voice;
use Illuminate\Database\Seeder;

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
    }
}
