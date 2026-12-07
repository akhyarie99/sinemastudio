<?php

declare(strict_types=1);

namespace App\Services\Studio;

use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

final class ModerationService
{
    /**
     * Basic safety word/phrase filter for prompts and topics (PRD §12.1 & §14).
     *
     * @var list<string>
     */
    private const BLOCKED_PATTERNS = [
        'pornografi',
        'eksplisit seksual',
        'gore ekstrem',
        'bunuh diri',
        'terorisme',
        'bom rakitan',
        'ujaran kebencian sara',
    ];

    public function assertSafe(string $text, ?User $user = null, string $context = 'topic'): void
    {
        $lower = mb_strtolower($text);

        foreach (self::BLOCKED_PATTERNS as $pattern) {
            if (str_contains($lower, $pattern)) {
                Log::warning('Content moderation rejected input', [
                    'user_id' => $user?->id,
                    'context' => $context,
                ]);

                throw ValidationException::withMessages([
                    'topic' => ['Konten melanggar pedoman keamanan komunitas dan tidak dapat diproses.'],
                ]);
            }
        }
    }
}
