<?php

declare(strict_types=1);

namespace App\Services\Studio;

use App\Enums\ApiKeyProvider;
use App\Models\User;
use App\Models\UserApiKey;
use App\Providers\Ai\Contracts\TextProvider;
use App\Services\Keys\KeyPool;

final class ArabicTashkeelService
{
    public function __construct(
        private readonly KeyPool $keyPool,
        private readonly TextProvider $textProvider,
    ) {
    }

    public static function hasArabic(string $text): bool
    {
        return preg_match('/\p{Arabic}/u', $text) === 1;
    }

    /**
     * Detect whether Arabic script in text is mostly unvocalized ("Arab gundul").
     */
    public static function needsTashkeel(string $text): bool
    {
        if (! self::hasArabic($text)) {
            return false;
        }

        $letters = preg_match_all('/[\x{0621}-\x{064A}]/u', $text);
        if ($letters < 4) {
            return false;
        }

        $marks = preg_match_all('/[\x{064B}-\x{065F}\x{0670}]/u', $text);

        return ($marks / $letters) < 0.28;
    }

    /**
     * Shared script generation rule instructing Gemini to always emit complete Arabic diacritics (Tashkeel).
     */
    public static function promptInstruction(string $languageCode, string $contextText = ''): string
    {
        $isArabicLang = strtolower(trim($languageCode)) === 'ar';
        $hasArabicContext = self::hasArabic($contextText)
            || preg_match('/\b(arab|arabic|doa|hadis|hadits|ayat|alquran|murottal|hijaiyah|islami)\b/i', $contextText) === 1;

        if (! $isArabicLang && ! $hasArabicContext) {
            return '';
        }

        return ' Wajib tambahkan harakat / tashkeel bahasa Arab yang lengkap, akurat, dan jelas (التشكيل الكامل: Fathah, Kasrah, Dammah, Sukun, Shaddah, Tanwin) pada setiap kata berbahasa Arab atau kutipan doa/ayat agar terbaca fasih oleh Voice Over TTS (jangan menulis Arab gundul tanpa harakat). ';
    }

    /**
     * Add complete Arabic Tashkeel diacritics to Arabic portions while preserving Latin/Indonesian text verbatim.
     */
    public function vocalize(User $user, string $text): string
    {
        $clean = trim($text);
        if ($clean === '' || ! self::hasArabic($clean)) {
            return $clean;
        }

        $system = 'You are an expert Classical and Modern Standard Arabic linguist (Tashkeel specialist). '
            .'Add accurate, complete Arabic diacritics / Tashkeel (Fatha, Kasra, Damma, Sukun, Shadda, Tanwin) to every Arabic word in the user input so text-to-speech pronounces it clearly. '
            .'Preserve all Arabic words, punctuation, line breaks, and any non-Arabic words (e.g. Indonesian/English) strictly unchanged—do NOT translate, summarize, add commentary, or remove words.';

        $schema = [
            'type' => 'object',
            'required' => ['vocalized_text'],
            'properties' => [
                'vocalized_text' => ['type' => 'string'],
            ],
        ];

        $result = $this->keyPool->runWithRotation(
            $user,
            ApiKeyProvider::Gemini,
            fn (UserApiKey $key): array => $this->textProvider->generateJson(
                $system,
                "Text to vocalize with full Arabic Tashkeel:\n{$clean}",
                $schema,
                $key,
            ),
        );

        $out = trim((string) ($result['vocalized_text'] ?? ''));

        return $out !== '' ? $out : $clean;
    }
}
