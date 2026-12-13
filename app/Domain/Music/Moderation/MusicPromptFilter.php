<?php

declare(strict_types=1);

namespace App\Domain\Music\Moderation;

use App\Domain\Music\Settings\MusicSettingsService;
use App\Models\MusicBlocklistTerm;

final class MusicPromptFilter
{
    public function __construct(
        private readonly MusicSettingsService $settings,
    ) {
    }

    /**
     * Inspect input lengths and blocklist terms BEFORE debiting credits.
     *
     * @param  array<string, mixed>  $input
     * @return array{allowed: bool, action: string, matched: list<array<string, string>>, reason: ?string}
     */
    public function inspect(array $input): array
    {
        $this->settings->ensureDefaultSeedData();

        $title = trim((string) ($input['title'] ?? ''));
        $prompt = trim((string) ($input['prompt'] ?? ''));
        $lyrics = trim((string) ($input['lyrics'] ?? ''));
        $styles = trim((string) ($input['styles'] ?? ''));

        $limits = (array) config('music.limits', []);
        if (mb_strlen($title) > (int) ($limits['title_max'] ?? 100)) {
            return $this->blocked('Judul lagu maksimal 100 karakter.', 'length', 'title');
        }
        if (mb_strlen($prompt) > (int) ($limits['prompt_max'] ?? 2000)) {
            return $this->blocked('Prompt musik maksimal 2000 karakter.', 'length', 'prompt');
        }
        if (mb_strlen($lyrics) > (int) ($limits['lyrics_max'] ?? 5000)) {
            return $this->blocked('Lirik maksimal 5000 karakter.', 'length', 'lyrics');
        }
        if (mb_strlen($styles) > (int) ($limits['styles_max'] ?? 1900)) {
            return $this->blocked('Tag gaya musik maksimal 1900 karakter.', 'length', 'styles');
        }

        $haystack = mb_strtolower(trim($title.' '.$prompt.' '.$lyrics.' '.$styles));
        $normalizedHaystack = preg_replace('/\s+/', ' ', $haystack) ?? $haystack;

        $terms = MusicBlocklistTerm::query()->where('is_active', true)->get();
        $matched = [];
        $hasBlock = false;

        foreach ($terms as $item) {
            $termLower = mb_strtolower(trim((string) $item->term));
            if ($termLower === '') {
                continue;
            }

            $pattern = '/(?<![a-z0-9])'.preg_quote($termLower, '/').'(?![a-z0-9])/iu';
            $isMatch = preg_match($pattern, $normalizedHaystack) === 1;

            if ($isMatch) {
                $matched[] = [
                    'term' => (string) $item->term,
                    'type' => (string) $item->type,
                    'action' => (string) $item->action,
                ];
                if ($item->action === 'block') {
                    $hasBlock = true;
                }
            }
        }

        if ($hasBlock) {
            $blockedTerms = array_values(array_unique(array_map(
                static fn (array $m): string => $m['term'],
                array_filter($matched, static fn (array $m): bool => $m['action'] === 'block'),
            )));

            return [
                'allowed' => false,
                'action' => 'block',
                'matched' => $matched,
                'reason' => 'Prompt ditolak oleh moderasi (mengandung kata terlarang / nama artis berhak cipta: '.implode(', ', $blockedTerms).'). Gunakan deskripsi gaya musik orisinal dan tidak ada kredit yang dipotong.',
            ];
        }

        return [
            'allowed' => true,
            'action' => $matched !== [] ? 'warn' : 'allow',
            'matched' => $matched,
            'reason' => null,
        ];
    }

    /**
     * @return array{allowed: bool, action: string, matched: list<array<string, string>>, reason: string}
     */
    private function blocked(string $reason, string $type, string $field): array
    {
        return [
            'allowed' => false,
            'action' => 'block',
            'matched' => [[
                'term' => $field,
                'type' => $type,
                'action' => 'block',
            ]],
            'reason' => $reason,
        ];
    }
}
