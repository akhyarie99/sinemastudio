<?php

declare(strict_types=1);

namespace App\Providers\Ai;

use App\Enums\AiModelKind;
use App\Exceptions\ProviderKeyException;
use App\Models\AiModel;
use App\Models\UserApiKey;
use App\Models\Voice;
use App\Providers\Ai\Contracts\TextProvider;
use App\Providers\Ai\Contracts\TtsProvider;
use App\Providers\Ai\Dto\AudioResult;
use App\Services\Studio\JsonSchemaValidator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

final class GeminiProvider implements TextProvider, TtsProvider
{
    public function __construct(
        private readonly JsonSchemaValidator $schemaValidator,
    ) {
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    public function generateJson(string $system, string $user, array $schema, UserApiKey $key): array
    {
        $secret = $key->decryptedSecret();
        $apiKey = trim($secret['api_key'] ?? '');
        if ($apiKey === '') {
            throw new ProviderKeyException('API key Gemini kosong.', 'KEY_INVALID');
        }

        $model = $this->resolveModel(AiModelKind::Text, 'gemini-3.5-flash-lite');
        $lastError = 'Respons AI tidak valid.';

        // Try up to 2 times (initial + 1 automatic retry if JSON/schema is malformed).
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $userPrompt = $attempt === 0
                ? $user
                : $user."\n\nPERINGATAN: Respons sebelumnya tidak sesuai JSON Schema. Kembalikan HANYA JSON valid sesuai schema.";

            $text = $this->callTextApi($model, $apiKey, $system, $userPrompt, $schema);
            $decoded = $this->decodeJson($text);

            if ($decoded !== null) {
                $validation = $this->schemaValidator->validate($decoded, $schema);
                if ($validation['valid']) {
                    return $decoded;
                }
                $lastError = implode('; ', $validation['errors']);
            } else {
                $lastError = 'Output AI bukan JSON yang valid.';
            }
        }

        throw new ProviderKeyException(
            'AI menghasilkan format data tidak sesuai. Silakan coba ulang.',
            'AI_INVALID_JSON',
            retryable: true,
            statusCode: 502,
        );
    }

    /**
     * @param  (callable(int, int): void)|null  $onProgress
     */
    public function synthesize(
        string $text,
        Voice $voice,
        ?string $styleNote,
        string $langCode,
        UserApiKey $key,
        ?callable $onProgress = null,
    ): AudioResult {
        $secret = $key->decryptedSecret();
        $apiKey = trim($secret['api_key'] ?? '');
        if ($apiKey === '') {
            throw new ProviderKeyException('API key Gemini kosong.', 'KEY_INVALID');
        }

        $model = $this->resolveModel(AiModelKind::Tts, 'gemini-3.8-flash-tts');
        // Keep ~40-55s per chunk (135 words / 950 chars) so 5-10 min scripts stay fast without exhausting free RPM/RPD.
        $chunks = $this->splitTextIntoChunks($text, 135, 950);
        $totalChunks = count($chunks);

        $pcmSegments = [];
        foreach ($chunks as $idx => $chunk) {
            if ($onProgress !== null) {
                $onProgress($idx + 1, $totalChunks);
            }
            if ($idx > 0 && ! app()->runningUnitTests()) {
                // Gentle spacing between chunks helps prevent free-tier Gemini TTS RPM bursts.
                usleep(2_000_000);
            }
            // Gemini 3.8 TTS speaks the prompt literally and rejects systemInstruction; pass pure narration text only.
            $rawPcm = $this->callTtsApi($model, $apiKey, $voice->provider_voice, trim($chunk));
            $pcmSegments[] = $this->trimPcmSilence($rawPcm, 24000, 40, 140);
        }

        $combinedPcm = $this->concatPcmWithCrossfade($pcmSegments, 24000, 40);
        $combinedPcm = $this->trimPcmSilence($combinedPcm, 24000, 40, 120);
        $wavBytes = $this->wrapPcmInWav($combinedPcm, 24000, 1, 16);
        $durationMs = max(1000, (int) round(strlen($combinedPcm) / (24000 * 2) * 1000));

        return new AudioResult(
            bytes: $wavBytes,
            mime: 'audio/wav',
            durationMs: $durationMs,
            extension: 'wav',
        );
    }

    /**
     * Synthesize a multi-turn 2-speaker podcast dialogue and return both combined WAV audio and per-turn timings.
     *
     * @param  list<array{speaker: string, voice: Voice, text: string}>  $turns
     * @param  (callable(int, int): void)|null  $onProgress
     * @return array{audio: AudioResult, timings: list<array{start_ms: int, end_ms: int}>}
     */
    public function synthesizeDialogue(
        array $turns,
        UserApiKey $key,
        ?callable $onProgress = null,
    ): array {
        $secret = $key->decryptedSecret();
        $apiKey = trim($secret['api_key'] ?? '');
        if ($apiKey === '') {
            throw new ProviderKeyException('API key Gemini kosong.', 'KEY_INVALID');
        }

        $model = $this->resolveModel(AiModelKind::Tts, 'gemini-3.8-flash-tts');
        $cleanTurns = array_values(array_filter($turns, fn (array $t): bool => trim((string) ($t['text'] ?? '')) !== ''));
        $totalTurns = count($cleanTurns);

        if ($totalTurns === 0) {
            throw new ProviderKeyException('Naskah dialog podcast tidak boleh kosong.', 'EMPTY_DIALOGUE', retryable: false, statusCode: 422);
        }

        $sampleRate = 24000;
        $bytesPerSecond = $sampleRate * 2;
        $pcmSegments = [];
        $timings = [];
        $cursorMs = 0;
        $previousSpeaker = null;

        foreach ($cleanTurns as $idx => $turn) {
            if ($onProgress !== null) {
                $onProgress($idx + 1, $totalTurns);
            }

            if ($idx > 0) {
                $gapMs = $previousSpeaker === $turn['speaker'] ? 90 : 180;
                $gapSamples = (int) round($sampleRate * ($gapMs / 1000));
                $pcmSegments[] = str_repeat("\0", $gapSamples * 2);
                $cursorMs += $gapMs;

                if (! app()->runningUnitTests()) {
                    usleep(1_200_000);
                }
            }

            $rawPcm = $this->callTtsApi($model, $apiKey, $turn['voice']->provider_voice, trim((string) $turn['text']));
            $trimmedPcm = $this->trimPcmSilence($rawPcm, $sampleRate, 35, 110);
            $turnDurationMs = max(250, (int) round((strlen($trimmedPcm) / $bytesPerSecond) * 1000));

            $pcmSegments[] = $trimmedPcm;
            $timings[] = [
                'start_ms' => $cursorMs,
                'end_ms' => $cursorMs + $turnDurationMs,
            ];

            $cursorMs += $turnDurationMs;
            $previousSpeaker = $turn['speaker'];
        }

        $combinedPcm = implode('', $pcmSegments);
        $wavBytes = $this->wrapPcmInWav($combinedPcm, $sampleRate, 1, 16);
        $totalDurationMs = max(1000, (int) round((strlen($combinedPcm) / $bytesPerSecond) * 1000));

        return [
            'audio' => new AudioResult(
                bytes: $wavBytes,
                mime: 'audio/wav',
                durationMs: $totalDurationMs,
                extension: 'wav',
            ),
            'timings' => $timings,
        ];
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    private function callTextApi(string $model, string $apiKey, string $system, string $user, array $schema): string
    {
        $baseUrl = rtrim((string) config('studio.providers.gemini_base_url'), '/');
        $candidates = array_values(array_unique([
            $model,
            'gemini-3.5-flash-lite',
            'gemini-3.5-flash',
            'gemini-flash-lite-latest',
            'gemini-3-flash-preview',
            'gemini-3.1-flash-lite',
            'gemini-flash-latest',
        ]));

        $lastStatus = 502;
        $lastBody = null;
        $hadConnectionError = false;

        foreach ($candidates as $candidateModel) {
            try {
                // Use 90s timeout to accommodate long-form (5-15 minute) story scripts.
                $response = Http::timeout(90)->post("{$baseUrl}/models/{$candidateModel}:generateContent?key={$apiKey}", [
                    'systemInstruction' => [
                        'parts' => [['text' => $system]],
                    ],
                    'contents' => [
                        ['role' => 'user', 'parts' => [['text' => $user]]],
                    ],
                    'generationConfig' => [
                        'responseMimeType' => 'application/json',
                        'responseSchema' => $this->stripUnsupportedSchemaKeywords($schema),
                        'temperature' => 0.7,
                    ],
                ]);
            } catch (ConnectionException) {
                $hadConnectionError = true;

                continue;
            }

            $hadConnectionError = false;

            if ($response->successful()) {
                /** @var string $rawText */
                $rawText = (string) ($response->json('candidates.0.content.parts.0.text') ?? '');

                return $rawText;
            }

            $lastStatus = $response->status();
            $lastBody = $response->json();

            // Retry with fallback model if the current model is unavailable, missing, or temporarily overloaded.
            if (in_array($lastStatus, [404, 500, 502, 503, 504], true)) {
                continue;
            }

            break;
        }

        if ($hadConnectionError) {
            throw new ProviderKeyException(
                'Koneksi ke Google Gemini terputus atau timeout. Silakan coba lagi.',
                'PROVIDER_UNREACHABLE',
                retryable: true,
                statusCode: 503,
            );
        }

        $this->throwIfError($lastStatus, $lastBody);

        return '';
    }

    private function callTtsApi(string $model, string $apiKey, string $voiceName, string $prompt): string
    {
        $baseUrl = rtrim((string) config('studio.providers.gemini_base_url'), '/');
        // Prioritize fast 3.8 Flash TTS models before legacy 2.5 preview TTS (which stalls >45s).
        $candidates = array_values(array_unique([
            $model,
            'gemini-3.8-flash-tts',
            'gemini-3.8-flash-lite-tts',
            'gemini-3.1-flash-tts-preview',
            'gemini-2.5-flash-preview-tts',
        ]));

        $response = null;
        $retriedRpm = false;

        foreach ($candidates as $candidateModel) {
            for ($attempt = 0; $attempt < 2; $attempt++) {
                try {
                    $response = Http::timeout(65)->post("{$baseUrl}/models/{$candidateModel}:generateContent?key={$apiKey}", [
                        'contents' => [
                            ['role' => 'user', 'parts' => [['text' => $prompt]]],
                        ],
                        'generationConfig' => [
                            'responseModalities' => ['AUDIO'],
                            'speechConfig' => [
                                'voiceConfig' => [
                                    'prebuiltVoiceConfig' => [
                                        'voiceName' => $voiceName,
                                    ],
                                ],
                            ],
                        ],
                    ]);
                } catch (ConnectionException) {
                    $response = null;
                    if (! app()->runningUnitTests()) {
                        usleep(800_000);
                    }

                    continue;
                }

                if ($response->successful()) {
                    break 2;
                }

                if ($response->status() === 429 && ! $retriedRpm && ! app()->runningUnitTests()) {
                    $retriedRpm = true;
                    // Free-tier TTS enforces strict RPM limits; wait briefly once before failing the key.
                    sleep(22);

                    continue;
                }

                if (! in_array($response->status(), [404, 500, 502, 503, 504], true)) {
                    break 2;
                }

                if (! app()->runningUnitTests()) {
                    usleep(600_000);
                }
            }
        }

        if ($response === null) {
            throw new ProviderKeyException(
                'Koneksi ke Gemini TTS terputus. Silakan coba lagi.',
                'PROVIDER_UNREACHABLE',
                retryable: true,
                statusCode: 503,
            );
        }

        $this->throwIfError($response->status(), $response->json());

        $inlineData = $response->json('candidates.0.content.parts.0.inlineData');
        $b64 = is_array($inlineData) ? (string) ($inlineData['data'] ?? '') : '';

        $decoded = base64_decode($b64, true);
        if ($decoded === false || $decoded === '') {
            throw new ProviderKeyException(
                'Provider TTS tidak mengembalikan data audio.',
                'AI_EMPTY_AUDIO',
                retryable: true,
                statusCode: 502,
            );
        }

        return $this->extractPcmFromAudioPayload($decoded);
    }

    /**
     * Extract only the 16-bit PCM `data` payload from RIFF/WAV containers, stripping headers AND
     * any trailing metadata chunks (such as Gemini 3.8 C2PA/SynthID JUMBF trailers) so seams stay glitch-free.
     */
    private function extractPcmFromAudioPayload(string $decoded): string
    {
        $len = strlen($decoded);
        if ($len >= 44 && str_starts_with($decoded, 'RIFF') && substr($decoded, 8, 4) === 'WAVE') {
            $offset = 12;
            while ($offset + 8 <= $len) {
                $chunkId = substr($decoded, $offset, 4);
                /** @var array{1: int} $sizeArr */
                $sizeArr = unpack('V', substr($decoded, $offset + 4, 4));
                $chunkSize = $sizeArr[1];
                $dataStart = $offset + 8;

                if ($chunkId === 'data') {
                    $actualSize = min($chunkSize, max(0, $len - $dataStart));
                    $actualSize -= ($actualSize % 2);

                    return substr($decoded, $dataStart, $actualSize);
                }

                $offset = $dataStart + $chunkSize + ($chunkSize % 2);
            }

            $fallback = substr($decoded, 44);

            return substr($fallback, 0, strlen($fallback) - (strlen($fallback) % 2));
        }

        return substr($decoded, 0, $len - ($len % 2));
    }

    private function throwIfError(int $status, mixed $body): void
    {
        if ($status < 400) {
            return;
        }

        $statusStr = is_array($body) ? strtoupper((string) ($body['error']['status'] ?? '')) : '';

        if ($status === 429 || $statusStr === 'RESOURCE_EXHAUSTED') {
            throw new ProviderKeyException(
                'Kuota API key Gemini habis, mencoba key berikutnya…',
                'KEY_QUOTA',
                retryable: true,
                statusCode: 429,
            );
        }

        if (in_array($status, [400, 401, 403], true)) {
            throw new ProviderKeyException(
                'API key Gemini tidak valid atau akses ditolak.',
                'KEY_INVALID',
                retryable: false,
                statusCode: 422,
            );
        }

        throw new ProviderKeyException(
            "Layanan Google Gemini sedang padat/gangguan sementara (HTTP {$status}). Silakan coba lagi sebentar.",
            'PROVIDER_ERROR',
            retryable: true,
            statusCode: 502,
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeJson(string $text): ?array
    {
        $clean = trim($text);
        if (str_starts_with($clean, '```')) {
            $clean = (string) preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $clean);
        }

        $decoded = json_decode($clean, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private function stripUnsupportedSchemaKeywords(array $schema): array
    {
        unset($schema['$schema'], $schema['additionalProperties'], $schema['minItems'], $schema['maxItems']);

        foreach ($schema as $key => $value) {
            if (is_array($value)) {
                $schema[$key] = $this->stripUnsupportedSchemaKeywords($value);
            }
        }

        return $schema;
    }

    /**
     * Split narration text into compact sentence-aligned chunks bounded by both word and character limits
     * so long 5-15 minute scripts do not exceed per-request TTS timeouts.
     *
     * @return list<string>
     */
    private function splitTextIntoChunks(string $text, int $maxWords, int $maxChars = 650): array
    {
        $rawSegments = preg_split('/(?<=[.!?؟۝])\s+|\R+/u', trim($text)) ?: [$text];
        $segments = [];

        foreach ($rawSegments as $segment) {
            $segment = trim($segment);
            if ($segment === '') {
                continue;
            }

            $words = preg_split('/\s+/u', $segment, -1, PREG_SPLIT_NO_EMPTY) ?: [$segment];
            if (count($words) <= $maxWords && mb_strlen($segment) <= $maxChars) {
                $segments[] = $segment;

                continue;
            }

            // Try splitting long sentences at Arabic/Latin clause punctuation first before hard word slicing.
            $subClauses = preg_split('/(?<=[،؛,;:])\s+/u', $segment) ?: [$segment];
            $buf = '';
            $bufWords = 0;
            $pushTokenList = function (array $tokens) use (&$segments, &$buf, &$bufWords, $maxWords, $maxChars): void {
                foreach ($tokens as $tok) {
                    $nextLen = $buf === '' ? mb_strlen($tok) : mb_strlen($buf) + 1 + mb_strlen($tok);
                    $tokWords = count(preg_split('/\s+/u', $tok, -1, PREG_SPLIT_NO_EMPTY) ?: [$tok]);
                    if ($bufWords > 0 && ($bufWords + $tokWords > $maxWords || $nextLen > $maxChars)) {
                        $segments[] = $buf;
                        $buf = $tok;
                        $bufWords = $tokWords;
                    } else {
                        $buf = $buf === '' ? $tok : "{$buf} {$tok}";
                        $bufWords += $tokWords;
                    }
                }
            };

            foreach ($subClauses as $clause) {
                $clause = trim($clause);
                if ($clause === '') {
                    continue;
                }
                $cWords = preg_split('/\s+/u', $clause, -1, PREG_SPLIT_NO_EMPTY) ?: [$clause];
                if (count($cWords) <= $maxWords && mb_strlen($clause) <= $maxChars) {
                    $pushTokenList([$clause]);
                } else {
                    $pushTokenList($cWords);
                }
            }
            if ($buf !== '') {
                $segments[] = $buf;
            }
        }

        $chunks = [];
        $current = '';
        $wordCount = 0;

        foreach ($segments as $sentence) {
            $sentenceWords = count(preg_split('/\s+/u', $sentence, -1, PREG_SPLIT_NO_EMPTY) ?: []);
            $nextChars = $current === '' ? mb_strlen($sentence) : mb_strlen($current) + 1 + mb_strlen($sentence);

            if ($wordCount > 0 && (($wordCount + $sentenceWords) > $maxWords || $nextChars > $maxChars)) {
                $chunks[] = trim($current);
                $current = $sentence;
                $wordCount = $sentenceWords;
            } else {
                $current = trim($current.' '.$sentence);
                $wordCount += $sentenceWords;
            }
        }

        if (trim($current) !== '') {
            $chunks[] = trim($current);
        }

        return $chunks !== [] ? $chunks : [$text];
    }

    /**
     * Concatenate 16-bit mono PCM chunks with a short linear crossfade.
     *
     * @param  list<string>  $segments
     */
    private function concatPcmWithCrossfade(array $segments, int $sampleRate, int $crossfadeMs): string
    {
        if (count($segments) === 1) {
            return $segments[0];
        }

        $fadeSamples = (int) round($sampleRate * ($crossfadeMs / 1000));
        $fadeBytes = $fadeSamples * 2;
        $output = $segments[0];

        $count = count($segments);
        for ($i = 1; $i < $count; $i++) {
            $next = $segments[$i];
            if (strlen($output) >= $fadeBytes && strlen($next) >= $fadeBytes) {
                $tail = substr($output, -$fadeBytes);
                $head = substr($next, 0, $fadeBytes);
                $mixed = '';

                for ($s = 0; $s < $fadeSamples; $s++) {
                    $alpha = $s / max(1, $fadeSamples - 1);
                    /** @var array{1: int} $u1 */
                    $u1 = unpack('s', substr($tail, $s * 2, 2));
                    /** @var array{1: int} $u2 */
                    $u2 = unpack('s', substr($head, $s * 2, 2));
                    $sample = (int) round(($u1[1] * (1.0 - $alpha)) + ($u2[1] * $alpha));
                    $sample = max(-32768, min(32767, $sample));
                    $mixed .= pack('s', $sample);
                }

                $output = substr($output, 0, -$fadeBytes).$mixed.substr($next, $fadeBytes);
            } else {
                $output .= $next;
            }
        }

        return $output;
    }

    /**
     * Trim excessive leading and trailing silence from 16-bit mono PCM so speech starts crisply near t=0.
     */
    private function trimPcmSilence(string $pcm, int $sampleRate, int $leadMs, int $tailMs): string
    {
        $totalSamples = intdiv(strlen($pcm), 2);
        if ($totalSamples < 4800) {
            return $pcm;
        }

        $threshold = 350;
        $firstActive = -1;
        $lastActive = -1;

        for ($i = 0; $i < $totalSamples; $i++) {
            /** @var array{1: int} $unpacked */
            $unpacked = unpack('s', substr($pcm, $i * 2, 2));
            if (abs($unpacked[1]) >= $threshold) {
                if ($firstActive === -1) {
                    $firstActive = $i;
                }
                $lastActive = $i;
            }
        }

        if ($firstActive === -1 || $lastActive <= $firstActive) {
            return $pcm;
        }

        $leadSamples = (int) round($sampleRate * ($leadMs / 1000));
        $tailSamples = (int) round($sampleRate * ($tailMs / 1000));
        $startSample = max(0, $firstActive - $leadSamples);
        $endSample = min($totalSamples - 1, $lastActive + $tailSamples);
        $sliceSamples = $endSample - $startSample + 1;

        if ($sliceSamples < 2400) {
            return $pcm;
        }

        return substr($pcm, $startSample * 2, $sliceSamples * 2);
    }

    private function wrapPcmInWav(string $pcmBytes, int $sampleRate, int $channels, int $bitsPerSample): string
    {
        $dataSize = strlen($pcmBytes);
        $byteRate = (int) ($sampleRate * $channels * ($bitsPerSample / 8));
        $blockAlign = (int) ($channels * ($bitsPerSample / 8));

        $header = 'RIFF'
            .pack('V', 36 + $dataSize)
            .'WAVE'
            .'fmt '
            .pack('V', 16)
            .pack('v', 1)
            .pack('v', $channels)
            .pack('V', $sampleRate)
            .pack('V', $byteRate)
            .pack('v', $blockAlign)
            .pack('v', $bitsPerSample)
            .'data'
            .pack('V', $dataSize);

        return $header.$pcmBytes;
    }

    private function resolveModel(AiModelKind $kind, string $fallback): string
    {
        $model = AiModel::query()
            ->where('kind', $kind)
            ->where('provider', 'gemini')
            ->where('is_default', true)
            ->where('is_active', true)
            ->first();

        return $model ? $model->provider_model : $fallback;
    }
}
