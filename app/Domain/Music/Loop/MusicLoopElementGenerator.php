<?php

declare(strict_types=1);

namespace App\Domain\Music\Loop;

use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Generates and caches seamless multi-frame RGBA PNG sequences for draggable
 * animated element layers (butterflies, coffee steam, falling leaves, bokeh lights,
 * candle glow, water shimmer) so static images feel alive in Looping Studio.
 */
final class MusicLoopElementGenerator
{
    public const PRESETS = [
        'butterfly' => [
            'label' => '🦋 Kupu-kupu Terbang',
            'description' => 'Kupu-kupu mengepak lembut & melayang di sekitar tanaman/bunga',
            'fps' => 16,
            'frames' => 16,
            'default_scale_pct' => 11,
            'hover_amp_x' => 0.035,
            'hover_amp_y' => 0.022,
            'hover_freq_x' => 1.4,
            'hover_freq_y' => 2.1,
        ],
        'coffee_steam' => [
            'label' => '☕ Uap Kopi Hangat',
            'description' => 'Kepulan uap tipis lembut naik perlahan dari cangkir kopi',
            'fps' => 12,
            'frames' => 18,
            'default_scale_pct' => 12,
            'hover_amp_x' => 0.004,
            'hover_amp_y' => 0.003,
            'hover_freq_x' => 0.9,
            'hover_freq_y' => 1.2,
        ],
        'falling_leaves' => [
            'label' => '🍂 Daun Berguguran',
            'description' => 'Daun musim gugur jatuh perlahan & bergoyang ditiup angin',
            'fps' => 14,
            'frames' => 20,
            'default_scale_pct' => 24,
            'hover_amp_x' => 0.015,
            'hover_amp_y' => 0.008,
            'hover_freq_x' => 0.8,
            'hover_freq_y' => 0.6,
        ],
        'bokeh_lights' => [
            'label' => '✨ Bokeh Cahaya Hangat',
            'description' => 'Pendar cahaya bokeh keemasan berkedip pelan di lampu atau jendela',
            'fps' => 12,
            'frames' => 18,
            'default_scale_pct' => 22,
            'hover_amp_x' => 0.006,
            'hover_amp_y' => 0.006,
            'hover_freq_x' => 0.7,
            'hover_freq_y' => 0.9,
        ],
        'candle_flame' => [
            'label' => '🕯️ Cahaya Lilin / Lampu',
            'description' => 'Sinar api lilin hangat bergoyang halus untuk meja kafe/kamar',
            'fps' => 14,
            'frames' => 14,
            'default_scale_pct' => 9,
            'hover_amp_x' => 0.002,
            'hover_amp_y' => 0.002,
            'hover_freq_x' => 1.5,
            'hover_freq_y' => 2.0,
        ],
        'water_shimmer' => [
            'label' => '🌊 Kilau Riak Air',
            'description' => 'Pantulan cahaya matahari/bulan berkilau pelan di permukaan air',
            'fps' => 12,
            'frames' => 16,
            'default_scale_pct' => 28,
            'hover_amp_x' => 0.008,
            'hover_amp_y' => 0.002,
            'hover_freq_x' => 1.0,
            'hover_freq_y' => 1.3,
        ],
        'fireplace_sparks' => [
            'label' => '🔥 Api Perapian & Bara',
            'description' => 'Nyala api perapian & percikan bara hangat untuk lobi hotel atau kabin',
            'fps' => 16,
            'frames' => 16,
            'default_scale_pct' => 16,
            'hover_amp_x' => 0.002,
            'hover_amp_y' => 0.003,
            'hover_freq_x' => 1.8,
            'hover_freq_y' => 2.2,
        ],
        'gold_dust' => [
            'label' => '🪄 Debu Emas Melayang',
            'description' => 'Partikel emas halus berkilau melayang tenang di lampu gantung atau jendela',
            'fps' => 14,
            'frames' => 20,
            'default_scale_pct' => 28,
            'hover_amp_x' => 0.012,
            'hover_amp_y' => 0.010,
            'hover_freq_x' => 0.7,
            'hover_freq_y' => 0.5,
        ],
        'snow_petals' => [
            'label' => '🌸 Kelopak / Salju Lembut',
            'description' => 'Kelopak bunga sakura atau butiran salju halus melayang pelan',
            'fps' => 14,
            'frames' => 20,
            'default_scale_pct' => 26,
            'hover_amp_x' => 0.014,
            'hover_amp_y' => 0.008,
            'hover_freq_x' => 0.9,
            'hover_freq_y' => 0.7,
        ],
    ];

    /**
     * @return array{
     *   pattern: string,
     *   fps: int,
     *   frames: int,
     *   hover_amp_x: float,
     *   hover_amp_y: float,
     *   hover_freq_x: float,
     *   hover_freq_y: float
     * }
     */
    public function ensureSequence(string $preset): array
    {
        if (! isset(self::PRESETS[$preset])) {
            throw new RuntimeException("Preset elemen animasi tidak dikenal: {$preset}");
        }
        if (! extension_loaded('gd')) {
            throw new RuntimeException('Ekstensi PHP GD diperlukan untuk membuat elemen animasi.');
        }

        $meta = self::PRESETS[$preset];
        $dir = storage_path("app/private/loop_elements/{$preset}_v1");
        File::ensureDirectoryExists($dir);

        $frames = $meta['frames'];
        $sentinel = "{$dir}/frame_".sprintf('%02d', $frames - 1).'.png';

        if (! is_file($sentinel)) {
            [$w, $h] = match ($preset) {
                'butterfly' => [160, 140],
                'coffee_steam' => [140, 200],
                'falling_leaves' => [220, 220],
                'bokeh_lights' => [220, 220],
                'candle_flame' => [120, 150],
                'water_shimmer' => [260, 110],
                'fireplace_sparks' => [220, 140],
                'gold_dust' => [240, 220],
                'snow_petals' => [220, 220],
            };

            for ($f = 0; $f < $frames; $f++) {
                $phase = ($f / $frames) * 2.0 * M_PI;
                $tNorm = $f / $frames;
                $img = imagecreatetruecolor($w, $h);
                if ($img === false) {
                    throw new RuntimeException("Gagal menginisialisasi frame elemen {$preset}.");
                }
                imagealphablending($img, false);
                imagesavealpha($img, true);
                $transparent = imagecolorallocatealpha($img, 0, 0, 0, 127);
                imagefill($img, 0, 0, $transparent);
                imagealphablending($img, true);

                match ($preset) {
                    'butterfly' => $this->drawButterfly($img, $w, $h, $phase),
                    'coffee_steam' => $this->drawCoffeeSteam($img, $w, $h, $tNorm),
                    'falling_leaves' => $this->drawFallingLeaves($img, $w, $h, $tNorm),
                    'bokeh_lights' => $this->drawBokehLights($img, $w, $h, $phase),
                    'candle_flame' => $this->drawCandleFlame($img, $w, $h, $phase),
                    'water_shimmer' => $this->drawWaterShimmer($img, $w, $h, $phase),
                    'fireplace_sparks' => $this->drawFireplaceSparks($img, $w, $h, $phase, $tNorm),
                    'gold_dust' => $this->drawGoldDust($img, $w, $h, $phase, $tNorm),
                    'snow_petals' => $this->drawSnowPetals($img, $w, $h, $tNorm),
                };

                imagepng($img, "{$dir}/frame_".sprintf('%02d', $f).'.png', 6);
                imagedestroy($img);
            }
        }

        return [
            'pattern' => "{$dir}/frame_%02d.png",
            'fps' => $meta['fps'],
            'frames' => $frames,
            'hover_amp_x' => $meta['hover_amp_x'],
            'hover_amp_y' => $meta['hover_amp_y'],
            'hover_freq_x' => $meta['hover_freq_x'],
            'hover_freq_y' => $meta['hover_freq_y'],
        ];
    }

    private function drawButterfly(\GdImage $img, int $w, int $h, float $phase): void
    {
        $cx = (int) round($w * 0.50);
        $cy = (int) round($h * 0.52 + sin($phase) * 5);

        // Flap ratio in [0.22 .. 1.0] smoothly over cycle
        $flap = 0.22 + 0.78 * (0.5 + 0.5 * cos($phase));
        $tilt = -0.32;

        // Soft warm ambient halo behind butterfly
        $haloCol = imagecolorallocatealpha($img, 253, 224, 71, 114);
        imagefilledellipse($img, $cx, $cy, 88, 72, $haloCol);

        $wingOuter = imagecolorallocatealpha($img, 251, 146, 60, 12);
        $wingInner = imagecolorallocatealpha($img, 253, 224, 71, 22);
        $wingEdge = imagecolorallocatealpha($img, 124, 45, 18, 28);

        foreach ([-1, 1] as $side) {
            // Upper wing polygon
            $upperPts = $this->rotatePoints($cx, $cy, $tilt, [
                [$side * 4, -6],
                [$side * (int) round(52 * $flap), -36],
                [$side * (int) round(56 * $flap), -10],
                [$side * (int) round(38 * $flap), 8],
                [$side * 4, 4],
            ]);
            imagefilledpolygon($img, $upperPts, $wingOuter);

            $upperInner = $this->rotatePoints($cx, $cy, $tilt, [
                [$side * 8, -5],
                [$side * (int) round(38 * $flap), -24],
                [$side * (int) round(40 * $flap), -8],
                [$side * 12, 2],
            ]);
            imagefilledpolygon($img, $upperInner, $wingInner);

            // Lower wing polygon
            $lowerPts = $this->rotatePoints($cx, $cy, $tilt, [
                [$side * 4, 2],
                [$side * (int) round(38 * $flap), 10],
                [$side * (int) round(32 * $flap), 34],
                [$side * (int) round(14 * $flap), 30],
                [$side * 3, 12],
            ]);
            imagefilledpolygon($img, $lowerPts, $wingEdge);
        }

        // Body & antennae
        $bodyPts = $this->rotatePoints($cx, $cy, $tilt, [[-2, -16], [2, -16], [2, 18], [-2, 18]]);
        $bodyCol = imagecolorallocatealpha($img, 45, 25, 12, 8);
        imagefilledpolygon($img, $bodyPts, $bodyCol);
    }

    /**
     * @param  list<array{int|float, int|float}>  $pts
     * @return list<int>
     */
    private function rotatePoints(int $cx, int $cy, float $angle, array $pts): array
    {
        $cos = cos($angle);
        $sin = sin($angle);
        $flat = [];
        foreach ($pts as [$x, $y]) {
            $flat[] = (int) round($cx + $x * $cos - $y * $sin);
            $flat[] = (int) round($cy + $x * $sin + $y * $cos);
        }

        return $flat;
    }

    private function drawCoffeeSteam(\GdImage $img, int $w, int $h, float $tNorm): void
    {
        $wisps = 3;
        for ($wisp = 0; $wisp < $wisps; $wisp++) {
            $phaseShift = $wisp / $wisps;
            $baseX = $w * (0.32 + $wisp * 0.18);

            for ($step = 0; $step < 26; $step++) {
                $prog = fmod(($step / 26) + $tNorm + $phaseShift, 1.0);
                $y = $h * (0.92 - $prog * 0.84);
                $sway = sin($prog * 2 * M_PI * 1.5 + $wisp * 1.4) * (10 + $prog * 12);
                $x = $baseX + $sway;

                // Fade gently at bottom (entry) and top (dissipation)
                $env = sin($prog * M_PI);
                $alpha = (int) round(127 - (52 * $env));
                $alpha = max(30, min(126, $alpha));
                $rad = (int) round(10 + $prog * 18);

                $col = imagecolorallocatealpha($img, 250, 248, 245, $alpha);
                imagefilledellipse($img, (int) round($x), (int) round($y), $rad * 2, (int) round($rad * 1.4), $col);
            }
        }
    }

    private function drawFallingLeaves(\GdImage $img, int $w, int $h, float $tNorm): void
    {
        $leaves = [
            ['x' => 0.22, 'offset' => 0.00, 'sway' => 16, 'rgb' => [234, 88, 12], 'size' => 13],
            ['x' => 0.55, 'offset' => 0.25, 'sway' => 20, 'rgb' => [217, 119, 6], 'size' => 11],
            ['x' => 0.78, 'offset' => 0.50, 'sway' => 14, 'rgb' => [185, 28, 28], 'size' => 12],
            ['x' => 0.38, 'offset' => 0.72, 'sway' => 18, 'rgb' => [245, 158, 11], 'size' => 10],
        ];

        foreach ($leaves as $idx => $lf) {
            $prog = fmod($tNorm + $lf['offset'], 1.0);
            $y = $prog * $h;
            $x = $lf['x'] * $w + sin($prog * 2 * M_PI * 1.5 + $idx) * $lf['sway'];
            $angle = $prog * 2 * M_PI + $idx;
            $s = $lf['size'];
            $env = sin($prog * M_PI);
            $alpha = max(18, min(124, (int) round(127 - 108 * pow($env, 0.55))));

            $col = imagecolorallocatealpha($img, $lf['rgb'][0], $lf['rgb'][1], $lf['rgb'][2], $alpha);
            $pts = $this->rotatePoints((int) round($x), (int) round($y), $angle, [
                [0, -$s],
                [(int) round($s * 0.65), 0],
                [0, $s],
                [(int) round(-$s * 0.65), 0],
            ]);
            imagefilledpolygon($img, $pts, $col);
        }
    }

    private function drawBokehLights(\GdImage $img, int $w, int $h, float $phase): void
    {
        $orbs = [
            ['x' => 0.28, 'y' => 0.35, 'r' => 26, 'p' => 0.0, 'rgb' => [253, 224, 71]],
            ['x' => 0.65, 'y' => 0.28, 'r' => 34, 'p' => 1.5, 'rgb' => [251, 191, 36]],
            ['x' => 0.48, 'y' => 0.62, 'r' => 22, 'p' => 3.0, 'rgb' => [249, 115, 22]],
            ['x' => 0.74, 'y' => 0.68, 'r' => 28, 'p' => 4.2, 'rgb' => [254, 240, 138]],
            ['x' => 0.22, 'y' => 0.72, 'r' => 18, 'p' => 5.1, 'rgb' => [253, 186, 116]],
        ];

        foreach ($orbs as $orb) {
            $pulse = 0.25 + 0.75 * (0.5 + 0.5 * sin($phase + $orb['p']));
            $ox = (int) round($orb['x'] * $w + sin($phase + $orb['p']) * 6);
            $oy = (int) round($orb['y'] * $h + cos($phase + $orb['p']) * 5);

            for ($step = 4; $step >= 1; $step--) {
                $r = (int) round($orb['r'] * ($step / 4));
                $alpha = max(35, min(126, (int) round(127 - (65 * $pulse * (1 - ($step - 1) / 5)))));
                $col = imagecolorallocatealpha($img, $orb['rgb'][0], $orb['rgb'][1], $orb['rgb'][2], $alpha);
                imagefilledellipse($img, $ox, $oy, $r * 2, $r * 2, $col);
            }
        }
    }

    private function drawCandleFlame(\GdImage $img, int $w, int $h, float $phase): void
    {
        $cx = (int) round($w * 0.5 + sin($phase * 2) * 2.5);
        $cy = (int) round($h * 0.56);
        $pulse = 0.8 + 0.2 * sin($phase * 2 + 0.6);

        // Warm outer ambient glow
        for ($s = 6; $s >= 1; $s--) {
            $rad = (int) round(($w * 0.44) * ($s / 6) * $pulse);
            $alpha = min(125, (int) round(127 - (48 * (1 - $s / 7))));
            $col = imagecolorallocatealpha($img, 251, 146, 60, $alpha);
            imagefilledellipse($img, $cx, $cy, $rad * 2, $rad * 2, $col);
        }

        // Teardrop inner flame
        $flameCol = imagecolorallocatealpha($img, 254, 240, 138, 12);
        $pts = [
            $cx, (int) round($cy - 28 * $pulse),
            $cx + 10, $cy + 4,
            $cx, $cy + 14,
            $cx - 10, $cy + 4,
        ];
        imagefilledpolygon($img, $pts, $flameCol);
    }

    private function drawWaterShimmer(\GdImage $img, int $w, int $h, float $phase): void
    {
        for ($row = 0; $row < 11; $row++) {
            $t = $row / 10;
            $y = (int) round($h * (0.12 + $t * 0.78));
            $pulse = 0.3 + 0.7 * (0.5 + 0.5 * sin($phase + $row * 0.9));
            $barW = (int) round($w * (0.32 + 0.42 * $t) * (0.85 + 0.15 * cos($phase + $row)));
            $offsetX = (int) round(sin($phase + $row * 0.7) * 14);
            $cx = (int) round($w * 0.5 + $offsetX);
            $alpha = max(25, min(124, (int) round(127 - 78 * $pulse)));
            $col = imagecolorallocatealpha($img, 255, 224, 155, $alpha);
            imagefilledrectangle($img, (int) ($cx - $barW / 2), $y - 2, (int) ($cx + $barW / 2), $y + 2, $col);
        }
    }

    private function drawFireplaceSparks(\GdImage $img, int $w, int $h, float $phase, float $tNorm): void
    {
        // Base warm amber hearth glow
        for ($i = 0; $i < 5; $i++) {
            $tx = (int) round($w * (0.20 + $i * 0.15));
            $ty = (int) round($h * 0.72);
            $rad = (int) round(38 + sin($phase * 2 + $i) * 8);
            for ($s = 4; $s >= 1; $s--) {
                $r = (int) round($rad * ($s / 4));
                $alpha = min(125, (int) round(127 - (46 * (1 - $s / 5))));
                $col = imagecolorallocatealpha($img, 249, 115, 22, $alpha);
                imagefilledellipse($img, $tx, $ty, $r * 2, (int) round($r * 1.4), $col);
            }
            // Inner flickering tongues
            $flickH = (int) round(34 + sin($phase * 3 + $i * 1.3) * 10);
            $flameCol = imagecolorallocatealpha($img, 254, 215, 102, 18);
            imagefilledpolygon($img, [
                $tx + (int) round(sin($phase * 2 + $i) * 4), $ty - $flickH,
                $tx + 12, $ty + 8,
                $tx - 12, $ty + 8,
            ], $flameCol);
        }

        // Rising embers
        for ($e = 0; $e < 10; $e++) {
            $prog = fmod($tNorm + ($e / 10), 1.0);
            $ex = (int) round($w * (0.16 + (($e * 37) % 68) / 100) + sin($prog * 2 * M_PI + $e) * 9);
            $ey = (int) round($h * (0.78 - $prog * 0.68));
            $alpha = max(16, min(124, (int) round(127 - 108 * sin($prog * M_PI))));
            $col = imagecolorallocatealpha($img, 253, 224, 71, $alpha);
            imagefilledellipse($img, $ex, $ey, 4, 4, $col);
        }
    }

    private function drawGoldDust(\GdImage $img, int $w, int $h, float $phase, float $tNorm): void
    {
        for ($i = 0; $i < 18; $i++) {
            $prog = fmod($tNorm + ($i / 18), 1.0);
            $gx = (int) round($w * (0.12 + (($i * 53) % 76) / 100) + sin($phase + $i * 0.8) * 12);
            $gy = (int) round($h * (0.88 - $prog * 0.76));
            $twinkle = 0.35 + 0.65 * (0.5 + 0.5 * sin($phase * 2 + $i));
            $env = sin($prog * M_PI);
            $alpha = max(24, min(125, (int) round(127 - 95 * $twinkle * $env)));
            $r = 3 + ($i % 3) * 2;
            $glowCol = imagecolorallocatealpha($img, 253, 224, 71, min(126, $alpha + 28));
            $coreCol = imagecolorallocatealpha($img, 254, 249, 195, $alpha);
            imagefilledellipse($img, $gx, $gy, $r * 3, $r * 3, $glowCol);
            imagefilledellipse($img, $gx, $gy, $r, $r, $coreCol);
        }
    }

    private function drawSnowPetals(\GdImage $img, int $w, int $h, float $tNorm): void
    {
        for ($i = 0; $i < 16; $i++) {
            $prog = fmod($tNorm + ($i / 16), 1.0);
            $px = (int) round($w * (0.10 + (($i * 43) % 80) / 100) + sin($prog * 2 * M_PI + $i) * 14);
            $py = (int) round($prog * $h);
            $env = sin($prog * M_PI);
            $alpha = max(20, min(124, (int) round(127 - 95 * pow($env, 0.6))));
            $isPetal = $i % 2 === 0;
            $col = $isPetal
                ? imagecolorallocatealpha($img, 253, 207, 224, $alpha)
                : imagecolorallocatealpha($img, 241, 245, 255, $alpha);
            $size = 5 + ($i % 3) * 2;
            imagefilledellipse($img, $px, $py, $size, $isPetal ? (int) round($size * 0.65) : $size, $col);
        }
    }
}
