<?php

declare(strict_types=1);

namespace App\Services\Visualizer;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class QuranAyahService
{
    /**
     * Fetch the 114 Surah index from AlQuran.cloud with long-lived cache.
     *
     * @return list<array{number: int, name_ar: string, name_en: string, ayahs_count: int}>
     */
    public function listSurahs(): array
    {
        /** @var list<array{number: int, name_ar: string, name_en: string, ayahs_count: int}> */
        return Cache::remember('visualizer:quran:surahs:v1', now()->addDays(30), function (): array {
            try {
                $res = Http::timeout(15)->acceptJson()->get('https://api.alquran.cloud/v1/surah');
            } catch (ConnectionException $e) {
                throw new RuntimeException('Gagal terhubung ke server Al-Qur\'an: '.$e->getMessage());
            }

            if (! $res->successful() || ! is_array($res->json('data'))) {
                throw new RuntimeException('Daftar surat Al-Qur\'an tidak tersedia sementara.');
            }

            $out = [];
            foreach ($res->json('data') as $row) {
                if (! is_array($row) || empty($row['number'])) {
                    continue;
                }
                $out[] = [
                    'number' => (int) $row['number'],
                    'name_ar' => trim((string) ($row['name'] ?? '')),
                    'name_en' => trim((string) ($row['englishName'] ?? '')),
                    'ayahs_count' => (int) ($row['numberOfAyahs'] ?? 7),
                ];
            }

            return $out;
        });
    }

    /**
     * Fetch Arabic Uthmani text + Indonesian/English translation for a Surah & ayah range.
     *
     * @return array{surah_number: int, surah_arabic: string, surah_english: string, lines: list<string>, lines_text: string, count: int}
     */
    public function fetchAyahRange(int $surah, int $from, int $to, string $lang = 'id'): array
    {
        $surah = max(1, min(114, $surah));
        $from = max(1, $from);
        $to = max($from, min($from + 39, $to));
        $edition = $lang === 'en' ? 'en.sahih' : 'id.indonesian';

        $data = Cache::remember("visualizer:quran:s{$surah}:{$edition}:v1", now()->addDays(30), function () use ($surah, $edition): array {
            try {
                $res = Http::timeout(20)
                    ->acceptJson()
                    ->get("https://api.alquran.cloud/v1/surah/{$surah}/editions/quran-uthmani,{$edition}");
            } catch (ConnectionException $e) {
                throw new RuntimeException('Gagal mengambil ayat Al-Qur\'an: '.$e->getMessage());
            }

            $editions = $res->json('data');
            if (! $res->successful() || ! is_array($editions) || count($editions) < 2) {
                throw new RuntimeException('Data ayat Al-Qur\'an tidak ditemukan untuk surat tersebut.');
            }

            return $editions;
        });

        $arEd = is_array($data[0] ?? null) ? $data[0] : [];
        $trEd = is_array($data[1] ?? null) ? $data[1] : [];

        $surahArabic = trim((string) ($arEd['name'] ?? ''));
        $surahEnName = trim((string) ($arEd['englishName'] ?? "Surah {$surah}"));
        $surahLabel = str_starts_with(strtoupper($surahEnName), 'SURAH')
            ? strtoupper($surahEnName)
            : 'SURAH '.strtoupper($surahEnName);

        $arAyahs = is_array($arEd['ayahs'] ?? null) ? $arEd['ayahs'] : [];
        $trMap = [];
        foreach (is_array($trEd['ayahs'] ?? null) ? $trEd['ayahs'] : [] as $trRow) {
            if (is_array($trRow) && isset($trRow['numberInSurah'])) {
                $trMap[(int) $trRow['numberInSurah']] = trim((string) ($trRow['text'] ?? ''));
            }
        }

        $lines = [];
        foreach ($arAyahs as $arRow) {
            if (! is_array($arRow) || ! isset($arRow['numberInSurah'])) {
                continue;
            }
            $num = (int) $arRow['numberInSurah'];
            if ($num < $from || $num > $to) {
                continue;
            }
            $arText = trim((string) ($arRow['text'] ?? ''));
            $trText = $trMap[$num] ?? '';
            if ($arText === '') {
                continue;
            }
            $lines[] = $trText !== '' ? "{$arText} | {$trText}" : $arText;
        }

        if ($lines === []) {
            throw new RuntimeException("Ayat {$from}–{$to} tidak tersedia pada surat #{$surah}.");
        }

        return [
            'surah_number' => $surah,
            'surah_arabic' => $surahArabic,
            'surah_english' => $surahLabel,
            'lines' => $lines,
            'lines_text' => implode("\n", $lines),
            'count' => count($lines),
        ];
    }
}
