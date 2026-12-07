<?php

declare(strict_types=1);

namespace App\Services\Visualizer;

use App\Enums\AiModelKind;
use App\Enums\ApiKeyProvider;
use App\Exceptions\ProviderKeyException;
use App\Models\AiModel;
use App\Models\User;
use App\Models\UserApiKey;
use App\Services\Keys\KeyPool;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

final class VisualizerSyncService
{
    public function __construct(
        private readonly KeyPool $keyPool,
    ) {
    }

    /**
     * Align existing lyrics or transcribe audio timestamps via user's Gemini KeyPool.
     *
     * @param  list<string>  $lines
     * @return list<array<string, mixed>>
     */
    public function syncWithGemini(
        User $user,
        string $wavBase64,
        string $mode,
        ?string $language,
        array $lines,
    ): array {
        if ($this->keyPool->acquire($user, ApiKeyProvider::Gemini) === null) {
            throw new ProviderKeyException(
                'Silakan pasang minimal 1 API key Google Gemini terlebih dahulu.',
                'NO_VALID_KEY',
                retryable: false,
                statusCode: 422,
            );
        }

        $isAlign = $mode === 'align';
        $langNote = trim((string) $language);

        if ($isAlign) {
            $count = count($lines);
            $numbered = [];
            foreach ($lines as $idx => $line) {
                $numbered[] = ($idx + 1).'. '.$line;
            }
            $prompt = "You are a precise lyric timing aligner for karaoke videos.\n"
                .'The attached audio is a song or narration'.($langNote !== '' ? " spoken/sung in {$langNote}" : '').". Below are its lyrics/lines, one numbered line per item.\n"
                ."For EVERY numbered line, find the moment the voice STARTS speaking or singing the first syllable of that line, and the moment the line ends. Times are measured from the beginning of the audio file and written as MM:SS.s (for example 01:23.4).\n"
                ."Rules:\n"
                ."- Return exactly {$count} items, one per line number, in order, none skipped and none merged.\n"
                ."- Start times must be increasing.\n"
                ."- Match each numbered line to its own occurrence in the audio, in order.\n"
                ."- Never place a line inside an instrumental-only section.\n"
                ."- Do not rewrite or translate the lines.\n"
                ."Lines:\n".implode("\n", $numbered);

            $schema = [
                'type' => 'ARRAY',
                'items' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'n' => ['type' => 'INTEGER'],
                        'start' => ['type' => 'STRING'],
                        'end' => ['type' => 'STRING'],
                    ],
                    'required' => ['n', 'start'],
                ],
            ];
        } else {
            $arabicNote = $langNote === 'Arabic' ? ' (write Arabic with full tashkeel only where you are confident)' : '';
            $prompt = 'Transcribe the spoken or sung lyrics of the attached audio line by line, one item per phrase as it would appear on a karaoke screen. Keep the original language and script'
                .$arabicNote.'. Do not translate. Skip instrumental-only parts. For each line give its start time from the beginning of the audio as MM:SS.s (for example 01:23.4).';

            $schema = [
                'type' => 'ARRAY',
                'items' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'start' => ['type' => 'STRING'],
                        'text' => ['type' => 'STRING'],
                    ],
                    'required' => ['start', 'text'],
                ],
            ];
        }

        $defaultModel = AiModel::query()
            ->where('kind', AiModelKind::Text)
            ->where('provider', 'gemini')
            ->where('is_default', true)
            ->where('is_active', true)
            ->value('provider_model');

        $candidates = array_values(array_unique(array_filter([
            is_string($defaultModel) ? $defaultModel : null,
            'gemini-3.5-flash-lite',
            'gemini-3.5-flash',
            'gemini-flash-lite-latest',
            'gemini-3-flash-preview',
            'gemini-flash-latest',
        ])));

        return $this->keyPool->runWithRotation(
            $user,
            ApiKeyProvider::Gemini,
            function (UserApiKey $key) use ($wavBase64, $prompt, $schema, $candidates): array {
                $secret = $key->decryptedSecret();
                $apiKey = trim($secret['api_key'] ?? '');
                if ($apiKey === '') {
                    throw new ProviderKeyException('API key Gemini kosong.', 'KEY_INVALID');
                }

                $baseUrl = rtrim((string) config('studio.providers.gemini_base_url'), '/');
                $lastStatus = 502;
                $hadConnectionError = false;

                foreach ($candidates as $candidateModel) {
                    try {
                        $response = Http::timeout(120)->post("{$baseUrl}/models/{$candidateModel}:generateContent?key={$apiKey}", [
                            'contents' => [[
                                'parts' => [
                                    ['inline_data' => ['mime_type' => 'audio/wav', 'data' => $wavBase64]],
                                    ['text' => $prompt],
                                ],
                            ]],
                            'generationConfig' => [
                                'temperature' => 0,
                                'responseMimeType' => 'application/json',
                                'responseSchema' => $schema,
                            ],
                        ]);
                    } catch (ConnectionException) {
                        $hadConnectionError = true;

                        continue;
                    }

                    $hadConnectionError = false;

                    if ($response->successful()) {
                        $rawText = (string) ($response->json('candidates.0.content.parts.0.text') ?? '');
                        $clean = trim((string) preg_replace('/^\s*```(?:json)?\s*|\s*```\s*$/i', '', $rawText));
                        $decoded = json_decode($clean, true);
                        if (is_array($decoded)) {
                            if (isset($decoded['lines']) && is_array($decoded['lines'])) {
                                return array_values(array_filter($decoded['lines'], 'is_array'));
                            }
                            if (isset($decoded['items']) && is_array($decoded['items'])) {
                                return array_values(array_filter($decoded['items'], 'is_array'));
                            }

                            return array_values(array_filter($decoded, 'is_array'));
                        }

                        throw new ProviderKeyException(
                            'Jawaban Gemini tidak terbaca sebagai JSON. Coba klik Auto-sync lagi.',
                            'AI_INVALID_JSON',
                            retryable: true,
                            statusCode: 502,
                        );
                    }

                    $lastStatus = $response->status();
                    if (in_array($lastStatus, [404, 500, 502, 503, 504], true)) {
                        continue;
                    }

                    break;
                }

                if ($hadConnectionError) {
                    throw new ProviderKeyException(
                        'Koneksi ke Google Gemini terputus atau timeout saat memproses audio.',
                        'PROVIDER_UNREACHABLE',
                        retryable: true,
                        statusCode: 503,
                    );
                }

                $body = $lastStatus;
                if ($body === 429) {
                    throw new ProviderKeyException('Kuota API key Gemini habis, mencoba key berikutnya…', 'KEY_QUOTA', retryable: true, statusCode: 429);
                }
                if (in_array($body, [400, 401, 403], true)) {
                    throw new ProviderKeyException('API key Gemini tidak valid atau akses ditolak.', 'KEY_INVALID', retryable: false, statusCode: 422);
                }

                throw new ProviderKeyException(
                    "Layanan Google Gemini sedang padat/gangguan sementara (HTTP {$lastStatus}). Silakan coba lagi sebentar.",
                    'PROVIDER_ERROR',
                    retryable: true,
                    statusCode: 502,
                );
            },
        );
    }
}
