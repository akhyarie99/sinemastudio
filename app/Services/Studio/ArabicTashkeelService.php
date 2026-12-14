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
        $lang = strtolower(trim($languageCode));
        $instructions = [];

        if ($lang === 'jv' || preg_match('/\b(basa jawa|bahasa jawa|ngoko|krama inggil|jawani)\b/i', $contextText) === 1) {
            $instructions[] = 'Wajib tulis naskah dalam Bahasa Jawa yang alami, luwes, dan enak dibacakan oleh Voice Over TTS (gunakan tingkat tutur Ngoko atau Krama sesuai tema/karakter, eja konsonan "dh"/"th" dan vokal "é"/"è" bila membantu ketepatan pelafalan agar logat Jawa terdengar jelas).';
        }

        $isArabicLang = $lang === 'ar';
        $hasArabicContext = self::hasArabic($contextText)
            || preg_match('/\b(arab|arabic|doa|hadis|hadits|ayat|alquran|murottal|hijaiyah|islami)\b/i', $contextText) === 1;

        if ($isArabicLang || $hasArabicContext) {
            $instructions[] = 'Wajib tambahkan harakat / tashkeel bahasa Arab yang lengkap, akurat, dan jelas (التشكيل الكامل: Fathah, Kasrah, Dammah, Sukun, Shaddah, Tanwin) pada setiap kata berbahasa Arab atau kutipan doa/ayat agar terbaca fasih oleh Voice Over TTS (jangan menulis Arab gundul tanpa harakat). '
                .'Jika naskah mencampur huruf Latin (Indonesia/Inggris) dengan tulisan Arab, WAJIB tempatkan setiap kalimat/kutipan Arab di baris tersendiri (pisahkan dengan baris baru sebelum dan sesudah teks Arab).';
        }

        return $instructions === [] ? '' : ' '.implode(' ', $instructions).' ';
    }

    /**
     * Separate Arabic script blocks onto their own lines whenever a line mixes Latin (ID/EN) and Arabic text,
     * so scripts are immediately clean for Voice Studio and RTL/LTR subtitles without manual line breaks.
     */
    public static function formatMultilingualLines(string $text): string
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $text);
        if (trim($normalized) === '' || ! self::hasArabic($normalized)) {
            return $text;
        }

        $lines = explode("\n", $normalized);
        $formatted = [];

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                $formatted[] = '';

                continue;
            }

            $hasLatin = preg_match('/\p{Latin}/u', $trimmed) === 1;
            if (! $hasLatin || ! self::hasArabic($trimmed)) {
                $formatted[] = $trimmed;

                continue;
            }

            $parts = preg_split(
                '/((?:[«"(]\s*)?\p{Arabic}(?:[\p{Arabic}\p{M}،؛؟ـ]+|\s+(?=[\p{Arabic}\p{M}]))*(?:\s*[.!؟،؛»")]+)?)/u',
                $trimmed,
                -1,
                PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY,
            );

            if ($parts === false) {
                $formatted[] = $trimmed;

                continue;
            }

            foreach ($parts as $part) {
                $piece = trim($part);
                if ($piece !== '') {
                    $formatted[] = $piece;
                }
            }
        }

        $result = implode("\n", $formatted);

        return trim((string) preg_replace("/\n{3,}/", "\n\n", $result));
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

        return self::formatMultilingualLines($out !== '' ? $out : $clean);
    }
}
