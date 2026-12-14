<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Language;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;

class LanguageSeeder extends Seeder
{
    public function run(): void
    {
        $languages = [
            ['id', 'Bahasa Indonesia', 'Bahasa Indonesia', 'id-ID'],
            ['en', 'English', 'English', 'en-US'],
            ['jv', 'Bahasa Jawa', 'Basa Jawa', 'jv-ID'],
            ['ms', 'Malay', 'Bahasa Melayu', 'ms-MY'],
            ['ar', 'Arabic', 'العربية', 'ar-XA'],
            ['es', 'Spanish', 'Español', 'es-ES'],
            ['ja', 'Japanese', '日本語', 'ja-JP'],
            ['zh', 'Chinese', '中文', 'cmn-CN'],
            ['ko', 'Korean', '한국어', 'ko-KR'],
            ['fr', 'French', 'Français', 'fr-FR'],
            ['de', 'German', 'Deutsch', 'de-DE'],
            ['ru', 'Russian', 'Русский', 'ru-RU'],
            ['pt', 'Portuguese', 'Português', 'pt-BR'],
            ['th', 'Thai', 'ภาษาไทย', 'th-TH'],
            ['hi', 'Hindi', 'हिन्दी', 'hi-IN'],
            ['tr', 'Turkish', 'Türkçe', 'tr-TR'],
        ];

        foreach ($languages as $index => [$code, $name, $nativeName, $ttsLangCode]) {
            Language::query()->updateOrCreate(
                ['code' => $code],
                [
                    'name' => $name,
                    'native_name' => $nativeName,
                    'tts_lang_code' => $ttsLangCode,
                    'is_active' => true,
                    'sort' => $index + 1,
                ]
            );
        }

        Cache::forget('api:catalog:v1');
    }
}
