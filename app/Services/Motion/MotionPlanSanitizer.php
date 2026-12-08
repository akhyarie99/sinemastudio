<?php

declare(strict_types=1);

namespace App\Services\Motion;

use App\Services\Studio\JsonSchemaValidator;

final class MotionPlanSanitizer
{
    public const PRESET_BACKGROUNDS = [
        'ruang_tamu',
        'kantor',
        'jalan_kota',
        'taman',
        'kelas',
        'papan_tulis',
        'gua_purba',
        'hutan',
        'peta_perkamen',
        'langit_malam',
        'studio_minimal',
    ];

    public const PRESET_EXPRESSIONS = ['datar', 'senang', 'sedih', 'kaget', 'marah', 'bingung', 'serius'];

    public const PRESET_ACTIONS = ['berdiri', 'berjalan', 'melambai', 'menunjuk', 'duduk', 'berpikir', 'berlari'];

    public function __construct(
        private readonly JsonSchemaValidator $validator,
    ) {
    }

    /**
     * JSON Schema v1 used both for AI structured output and server-side validation.
     *
     * @return array<string, mixed>
     */
    public static function schema(): array
    {
        return [
            'type' => 'object',
            'required' => ['version', 'style', 'orientation', 'fps', 'scenes'],
            'properties' => [
                'version' => ['type' => 'integer'],
                'style' => ['type' => 'string'],
                'orientation' => ['type' => 'string', 'enum' => ['9:16', '16:9']],
                'fps' => ['type' => 'integer'],
                'palette' => [
                    'type' => 'object',
                    'properties' => [
                        'bg' => ['type' => 'string'],
                        'accent' => ['type' => 'string'],
                        'ink' => ['type' => 'string'],
                    ],
                ],
                'scenes' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'items' => [
                        'type' => 'object',
                        'required' => ['id', 'duration_ms', 'narration', 'background'],
                        'properties' => [
                            'id' => ['type' => 'string'],
                            'start_ms' => ['type' => 'integer'],
                            'duration_ms' => ['type' => 'integer'],
                            'title_big' => ['type' => 'string'],
                            'title_small' => ['type' => 'string'],
                            'narration' => ['type' => 'string'],
                            'subtitle' => ['type' => 'string'],
                            'background' => [
                                'type' => 'object',
                                'properties' => [
                                    'preset' => ['type' => 'string'],
                                    'variant' => ['type' => 'integer'],
                                ],
                            ],
                            'actors' => [
                                'type' => 'array',
                                'items' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'id' => ['type' => 'string'],
                                        'type' => ['type' => 'string'],
                                        'variant' => ['type' => 'string'],
                                        'pos' => ['type' => 'array', 'items' => ['type' => 'number']],
                                        'scale' => ['type' => 'number'],
                                        'expression' => ['type' => 'string'],
                                        'action' => ['type' => 'string'],
                                        'props' => ['type' => 'array', 'items' => ['type' => 'string']],
                                    ],
                                ],
                            ],
                            'objects' => [
                                'type' => 'array',
                                'items' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'type' => ['type' => 'string'],
                                        'pos' => ['type' => 'array', 'items' => ['type' => 'number']],
                                    ],
                                ],
                            ],
                            'camera' => [
                                'type' => 'object',
                                'properties' => [
                                    'move' => ['type' => 'string'],
                                ],
                            ],
                            'transition_in' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * Sanitize, clamp, strip unknown fields, and align timings to audio duration.
     *
     * @param  array<string, mixed>  $raw
     * @return array{plan: array<string, mixed>, fixes: list<string>}
     */
    public function sanitize(
        array $raw,
        string $styleRenderer,
        string $orientation = '9:16',
        ?int $audioDurationMs = null,
    ): array {
        $fixes = [];

        $allowedRoot = ['version', 'style', 'secondary_style', 'fusion_mode', 'orientation', 'fps', 'palette', 'scenes'];
        foreach (array_keys($raw) as $key) {
            if (! in_array($key, $allowedRoot, true)) {
                $fixes[] = "Properti asing '{$key}' dihapus";
            }
        }

        $rawScenes = is_array($raw['scenes'] ?? null) ? $raw['scenes'] : [];
        if ($rawScenes === []) {
            $rawScenes = [[
                'id' => 's1',
                'duration_ms' => 5000,
                'title_big' => 'MULAI CERITA',
                'narration' => 'Cerita dimulai di sini.',
                'subtitle' => 'Cerita dimulai di sini.',
                'background' => ['preset' => 'studio_minimal', 'variant' => 1],
            ]];
            $fixes[] = 'Menambahkan 1 adegan default karena daftar adegan kosong';
        }

        $paletteRaw = is_array($raw['palette'] ?? null) ? $raw['palette'] : [];
        $fallbackPalette = $this->storyFallbackPalette($rawScenes, $styleRenderer);
        $palette = [
            'bg' => $this->hexColor($paletteRaw['bg'] ?? null, $fallbackPalette['bg']),
            'accent' => $this->hexColor($paletteRaw['accent'] ?? null, $fallbackPalette['accent']),
            'ink' => $this->hexColor($paletteRaw['ink'] ?? null, $fallbackPalette['ink']),
        ];

        $fps = (int) ($raw['fps'] ?? 30);
        if ($fps !== 30) {
            $fixes[] = "FPS disesuaikan dari {$fps} ke 30";
            $fps = 30;
        }

        $orient = in_array($raw['orientation'] ?? '', ['9:16', '16:9'], true)
            ? (string) $raw['orientation']
            : $orientation;

        $minMs = (int) config('studio.motion.scene_min_ms', 3000);
        $maxMs = (int) config('studio.motion.scene_max_ms', 7000);
        $scenes = [];
        $cursorMs = 0;

        foreach (array_values($rawScenes) as $index => $scene) {
            if (! is_array($scene)) {
                continue;
            }

            $sceneId = is_string($scene['id'] ?? null) && $scene['id'] !== '' ? $scene['id'] : 's'.($index + 1);
            $durationMs = (int) ($scene['duration_ms'] ?? 5000);
            if ($durationMs < $minMs || $durationMs > $maxMs) {
                $clamped = max($minMs, min($maxMs, $durationMs));
                $fixes[] = "Durasi {$sceneId} disesuaikan dari {$durationMs}ms ke {$clamped}ms";
                $durationMs = $clamped;
            }

            $narration = trim((string) ($scene['narration'] ?? ''));
            $subtitle = trim((string) ($scene['subtitle'] ?? $narration));
            $titleBig = trim((string) ($scene['title_big'] ?? ''));
            $words = preg_split('/\s+/', $titleBig, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if (count($words) > 6) {
                $titleBig = implode(' ', array_slice($words, 0, 6));
                $fixes[] = "Judul besar {$sceneId} dipotong menjadi maksimal 6 kata";
            }

            $bgRaw = is_array($scene['background'] ?? null) ? $scene['background'] : [];
            $preset = (string) ($bgRaw['preset'] ?? 'studio_minimal');
            if (! in_array($preset, self::PRESET_BACKGROUNDS, true)) {
                $fixes[] = "Preset latar '{$preset}' diganti ke studio_minimal";
                $preset = 'studio_minimal';
            }

            $actors = [];
            $rawActors = is_array($scene['actors'] ?? null) ? $scene['actors'] : [];
            if (count($rawActors) > 3) {
                $rawActors = array_slice($rawActors, 0, 3);
                $fixes[] = "Jumlah aktor {$sceneId} dibatasi maksimal 3";
            }
            foreach (array_values($rawActors) as $aIdx => $actor) {
                if (! is_array($actor)) {
                    continue;
                }
                $pos = is_array($actor['pos'] ?? null) ? $actor['pos'] : [0.5, 0.77];
                $rawX = (float) ($pos[0] ?? 0.5);
                $rawY = (float) ($pos[1] ?? 0.77);
                $px = max(0.20, min(0.80, $rawX));
                $py = max(0.70, min(0.82, $rawY < 0.62 ? 0.77 : $rawY));
                $scale = max(0.55, min(1.8, (float) ($actor['scale'] ?? 1.0)));

                $expr = (string) ($actor['expression'] ?? 'datar');
                if (! in_array($expr, self::PRESET_EXPRESSIONS, true)) {
                    $expr = 'datar';
                }

                $action = (string) ($actor['action'] ?? 'berdiri');
                if (! in_array($action, self::PRESET_ACTIONS, true)) {
                    $action = 'berdiri';
                }

                $actors[] = [
                    'id' => is_string($actor['id'] ?? null) ? $actor['id'] : 'a'.($aIdx + 1),
                    'type' => is_string($actor['type'] ?? null) ? $actor['type'] : $styleRenderer,
                    'variant' => is_string($actor['variant'] ?? null) ? $actor['variant'] : 'dewasa',
                    'pos' => [round($px, 3), round($py, 3)],
                    'scale' => round($scale, 2),
                    'expression' => $expr,
                    'action' => $action,
                    'props' => is_array($actor['props'] ?? null) ? array_values(array_map('strval', $actor['props'])) : [],
                ];
            }

            $objects = [];
            $rawObjects = is_array($scene['objects'] ?? null) ? array_slice($scene['objects'], 0, 6) : [];
            foreach ($rawObjects as $obj) {
                if (! is_array($obj)) {
                    continue;
                }
                $objType = (string) ($obj['type'] ?? 'ikon');
                $opos = is_array($obj['pos'] ?? null) ? $obj['pos'] : [0.76, 0.77];
                $ox = max(0.14, min(0.86, (float) ($opos[0] ?? 0.76)));
                $rawOy = (float) ($opos[1] ?? 0.77);
                $isSkyObj = preg_match('/awan|lampu|ide|jam|bulan|matahari|bintang/i', $objType) === 1;
                $oy = $isSkyObj
                    ? max(0.18, min(0.42, $rawOy > 0.55 ? 0.30 : $rawOy))
                    : max(0.72, min(0.81, $rawOy < 0.62 ? 0.77 : $rawOy));
                $objects[] = [
                    'type' => $objType,
                    'pos' => [round($ox, 3), round($oy, 3)],
                ];
            }

            $cameraRaw = is_array($scene['camera'] ?? null) ? $scene['camera'] : [];
            $cameraMoves = ['zoom_in_pelan', 'zoom_out', 'pan_kiri', 'pan_kanan', 'follow_actor', 'handheld'];
            $cameraMove = is_string($cameraRaw['move'] ?? null) && trim($cameraRaw['move']) !== ''
                ? trim($cameraRaw['move'])
                : $cameraMoves[$index % count($cameraMoves)];

            if ($actors === [] && in_array($styleRenderer, [
                'stickman',
                'stickman_prehistoric',
                'flat',
                'whiteboard',
                'papercut',
                'roblox_blocky',
                'muslim_flat',
                'dark_silhouette',
                'chibi_2d',
            ], true)) {
                $actors[] = $this->inferFallbackActor($narration, $styleRenderer, $index);
                $fixes[] = "Menambahkan aktor otomatis untuk adegan {$sceneId}";
            }

            $sceneEntry = [
                'id' => $sceneId,
                'start_ms' => $cursorMs,
                'duration_ms' => $durationMs,
                'title_big' => $titleBig,
                'title_small' => trim((string) ($scene['title_small'] ?? '')),
                'narration' => $narration,
                'subtitle' => $subtitle,
                'background' => [
                    'preset' => $preset,
                    'variant' => max(1, min(3, (int) ($bgRaw['variant'] ?? (($index % 3) + 1)))),
                ],
                'actors' => $actors,
                'objects' => $objects,
                'camera' => ['move' => $cameraMove],
                'transition_in' => in_array($scene['transition_in'] ?? '', ['fade', 'cut', 'slide'], true)
                    ? (string) $scene['transition_in']
                    : 'fade',
            ];
            if (is_string($scene['style'] ?? null) && trim($scene['style']) !== '') {
                $sceneEntry['style'] = trim($scene['style']);
            }
            $scenes[] = $sceneEntry;

            $cursorMs += $durationMs;
        }

        $scenes = $this->diversifyScenes($scenes, $fixes);

        if ($audioDurationMs !== null && $audioDurationMs > 0 && $scenes !== []) {
            $scenes = $this->alignScenesToAudio($scenes, $audioDurationMs);
            $fixes[] = "Waktu adegan diselaraskan proporsional ke durasi audio ({$audioDurationMs}ms)";
        }

        $plan = [
            'version' => 1,
            'style' => $styleRenderer,
            'orientation' => $orient,
            'fps' => $fps,
            'palette' => $palette,
            'scenes' => $scenes,
        ];
        if (is_string($raw['secondary_style'] ?? null) && trim($raw['secondary_style']) !== '') {
            $plan['secondary_style'] = trim($raw['secondary_style']);
        }
        if (in_array($raw['fusion_mode'] ?? '', ['none', 'alternate', 'kinetic_overlay'], true)) {
            $plan['fusion_mode'] = (string) $raw['fusion_mode'];
        }

        $check = $this->validator->validate($plan, self::schema());
        if (! $check['valid']) {
            $fixes = array_merge($fixes, $check['errors']);
        }

        return [
            'plan' => $plan,
            'fixes' => $fixes,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $scenes
     * @return list<array<string, mixed>>
     */
    public function alignScenesToAudio(array $scenes, int $audioDurationMs): array
    {
        $weights = [];
        $totalWeight = 0;

        foreach ($scenes as $scene) {
            $narration = trim((string) ($scene['narration'] ?? ''));
            $chars = mb_strlen((string) preg_replace('/\s+/', ' ', $narration));
            $commas = substr_count($narration, ',') + substr_count($narration, ';') + substr_count($narration, ':');
            $ends = (int) preg_match_all('/[.!?…]/u', $narration);
            $effort = max(1, $chars + ($commas * 6) + ($ends * 14));
            $weights[] = $effort;
            $totalWeight += $effort;
        }

        $cursor = 0;
        $lastIndex = count($scenes) - 1;

        foreach ($scenes as $i => $scene) {
            $duration = $i === $lastIndex
                ? max(1000, $audioDurationMs - $cursor)
                : max(1000, (int) round($audioDurationMs * ($weights[$i] / max(1, $totalWeight))));

            $scenes[$i]['start_ms'] = $cursor;
            $scenes[$i]['duration_ms'] = $duration;
            $cursor += $duration;
        }

        return $scenes;
    }

    private function hexColor(mixed $value, string $fallback): string
    {
        if (is_string($value) && preg_match('/^#[0-9A-Fa-f]{6}$/', trim($value)) === 1) {
            return strtoupper(trim($value));
        }

        return $fallback;
    }

    /**
     * Synthesize an expressive fallback actor when the AI omits `actors` on character-driven scenes.
     *
     * @return array<string, mixed>
     */
    private function inferFallbackActor(string $narration, string $styleRenderer, int $index): array
    {
        $lower = mb_strtolower($narration);

        $actionCycle = ['berjalan', 'menunjuk', 'berpikir', 'melambai', 'berlari', 'duduk', 'berdiri'];
        $action = $actionCycle[$index % count($actionCycle)];
        if (preg_match('/lari|kejar|buru|kabur|cepat/u', $lower) === 1) {
            $action = 'berlari';
        } elseif (preg_match('/jalan|jejak|telusur|melangkah|pergi|mengembara/u', $lower) === 1) {
            $action = 'berjalan';
        } elseif (preg_match('/pikir|tanya|kenapa|bingung|ingat|rencana/u', $lower) === 1) {
            $action = 'berpikir';
        } elseif (preg_match('/tunjuk|lihat|fokus|itu|tujuan|arah/u', $lower) === 1) {
            $action = 'menunjuk';
        } elseif (preg_match('/duduk|istirahat|santai|diam|api unggun/u', $lower) === 1) {
            $action = 'duduk';
        } elseif (preg_match('/halo|hai|selamat|teman|panggil/u', $lower) === 1) {
            $action = 'melambai';
        }

        $expression = 'serius';
        if (preg_match('/senang|tawa|gembira|bahagia|hebat|sukses|berhasil/u', $lower) === 1) {
            $expression = 'senang';
        } elseif (preg_match('/sedih|gagal|takut|kecewa|menangis/u', $lower) === 1) {
            $expression = preg_match('/tidak ada rasa takut|takut/u', $lower) === 1 && str_contains($lower, 'tidak')
                ? 'serius'
                : 'sedih';
        } elseif (preg_match('/kaget|tiba-tiba|wow|ternyata|kejutan/u', $lower) === 1) {
            $expression = 'kaget';
        } elseif (preg_match('/marah|kesal|geram|benci/u', $lower) === 1) {
            $expression = 'marah';
        } elseif (preg_match('/bingung|kenapa|entah|aneh|\?/u', $lower) === 1) {
            $expression = 'bingung';
        }

        $props = $styleRenderer === 'stickman_prehistoric'
            ? (str_contains($lower, 'api') || str_contains($lower, 'malam') || str_contains($lower, 'gua') ? ['obor'] : ['tombak'])
            : (str_contains($lower, 'kerja') || str_contains($lower, 'laptop') ? ['kacamata', 'laptop'] : []);

        $xAnchors = [0.36, 0.62, 0.5, 0.4, 0.58];

        return [
            'id' => 'a_auto_'.($index + 1),
            'type' => 'stickman',
            'variant' => $styleRenderer === 'stickman_prehistoric' ? 'purba' : 'dewasa',
            'pos' => [$xAnchors[$index % count($xAnchors)], 0.77],
            'scale' => 1.08,
            'expression' => $expression,
            'action' => $action,
            'props' => $props,
        ];
    }

    /**
     * Pick a story-specific cohesive fallback palette based on mood keywords or narrative hash.
     *
     * @param  array<int, mixed>  $rawScenes
     * @return array{bg: string, accent: string, ink: string}
     */
    private function storyFallbackPalette(array $rawScenes, string $styleRenderer): array
    {
        $combined = '';
        foreach (array_slice($rawScenes, 0, 3) as $sc) {
            if (is_array($sc)) {
                $combined .= ' '.(string) ($sc['narration'] ?? '');
            }
        }
        $lower = mb_strtolower($combined);

        if (preg_match('/misteri|hilang|hantu|seram|malam|gelap|horor|kutukan|tragedi/u', $lower) === 1) {
            return ['bg' => '#E2E8F0', 'accent' => '#DC2626', 'ink' => '#0F172A'];
        }
        if (preg_match('/sejarah|kerajaan|perang|nusantara|purba|kolonial|penjajahan/u', $lower) === 1) {
            return ['bg' => '#F3E5AB', 'accent' => '#B45309', 'ink' => '#291D0D'];
        }
        if (preg_match('/islam|nabi|allah|doa|masjid|iman|sedekah|surga/u', $lower) === 1) {
            return ['bg' => '#ECFDF5', 'accent' => '#059669', 'ink' => '#064E3B'];
        }
        if (preg_match('/uang|bisnis|sukses|kaya|kantor|investasi|cuan/u', $lower) === 1) {
            return ['bg' => '#EFF6FF', 'accent' => '#2563EB', 'ink' => '#0F172A'];
        }

        $pool = [
            ['bg' => '#FFF1D6', 'accent' => '#F59E0B', 'ink' => '#1B1B1B'],
            ['bg' => '#FDF2F8', 'accent' => '#EC4899', 'ink' => '#1E1B4B'],
            ['bg' => '#F0F9FF', 'accent' => '#0284C7', 'ink' => '#0F172A'],
            ['bg' => '#FEF9C3', 'accent' => '#EA580C', 'ink' => '#1C1917'],
        ];
        $idx = abs(crc32($styleRenderer.'|'.$combined)) % count($pool);

        return $pool[$idx];
    }

    /**
     * Break up monotonous camera moves, transitions, and corner-pinned staging across multi-scene plans.
     *
     * @param  array<int, array<string, mixed>>  $scenes
     * @param  list<string>  $fixes
     * @return array<int, array<string, mixed>>
     */
    private function diversifyScenes(array $scenes, array &$fixes): array
    {
        if (count($scenes) < 2) {
            return $scenes;
        }

        $moves = array_map(fn (array $s): string => (string) ($s['camera']['move'] ?? ''), $scenes);
        $sameCamera = count(array_unique($moves)) <= 1;

        $transitions = array_map(fn (array $s): string => (string) ($s['transition_in'] ?? 'fade'), $scenes);
        $sameTrans = count(array_unique($transitions)) <= 1;

        $leadXs = [];
        foreach ($scenes as $s) {
            $firstActor = $s['actors'][0] ?? null;
            if (is_array($firstActor) && is_array($firstActor['pos'] ?? null)) {
                $leadXs[] = (string) round((float) ($firstActor['pos'][0] ?? 0.5), 2);
            }
        }
        $sameBlocking = count($leadXs) >= 2 && count(array_unique($leadXs)) <= 1;

        $camCycle = ['zoom_in_pelan', 'pan_kanan', 'follow_actor', 'zoom_out', 'pan_kiri', 'handheld'];
        $transCycle = ['fade', 'slide', 'cut', 'slide', 'fade'];
        $xAnchors = [0.38, 0.62, 0.48, 0.34, 0.66];
        $scaleCycle = [1.02, 1.16, 0.96, 1.24, 1.06];

        foreach ($scenes as $idx => &$scene) {
            if ($sameCamera) {
                $scene['camera'] = ['move' => $camCycle[$idx % count($camCycle)]];
            }
            if ($sameTrans) {
                $scene['transition_in'] = $idx === 0 ? 'fade' : $transCycle[$idx % count($transCycle)];
            }
            if ($sameBlocking && is_array($scene['actors'] ?? null) && $scene['actors'] !== []) {
                foreach ($scene['actors'] as $aIdx => &$actor) {
                    $baseX = $xAnchors[($idx + $aIdx) % count($xAnchors)];
                    if (count($scene['actors']) > 1 && $aIdx > 0) {
                        $baseX = $baseX > 0.5 ? 0.3 : 0.7;
                    }
                    $actor['pos'][0] = round($baseX, 3);
                    if (abs((float) ($actor['scale'] ?? 1.0) - 1.0) < 0.05) {
                        $actor['scale'] = $scaleCycle[($idx + $aIdx) % count($scaleCycle)];
                    }
                }
                unset($actor);
            }
        }
        unset($scene);

        if ($sameCamera || $sameTrans || $sameBlocking) {
            $fixes[] = 'Variasi kamera, transisi, dan blocking karakter ditingkatkan otomatis agar tidak monoton';
        }

        return $scenes;
    }
}
