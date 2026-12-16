<?php

declare(strict_types=1);

namespace App\Domain\Music\Loop;

use RuntimeException;

/**
 * Generates high-resolution calming atmospheric, gradient, landscape, and retro-aesthetic
 * background PNGs locally via PHP GD (zero API quota, instant availability for Looping Studio).
 */
final class MusicLoopAtmosphereGenerator
{
    public const PRESETS = [
        'sunset_lake' => [
            'label' => '🌅 Gradien Senja & Danau',
            'description' => 'Langit senja hangat keemasan dengan pantulan air danau tenang',
        ],
        'aurora_night' => [
            'label' => '🌌 Aurora Malam Tenang',
            'description' => 'Langit malam indigo dengan pendar aurora hijau-ungu dan pegunungan',
        ],
        'ocean_moon' => [
            'label' => '🌊 Laut Malam & Bulan',
            'description' => 'Ombak laut malam biru dalam dengan cahaya bulan yang lembut',
        ],
        'retro_synth' => [
            'label' => '🌆 Retro Sunset / Lo-Fi',
            'description' => 'Atmosfer matahari retro ungu-amber bergaya animasi lo-fi senja',
        ],
        'misty_forest' => [
            'label' => '🌲 Kabut Hutan Pagi',
            'description' => 'Siluet pegunungan berkabut dengan nuansa hijau pagi yang sejuk',
        ],
        'warm_amber' => [
            'label' => '🕯️ Bokeh Hangat Lo-Fi',
            'description' => 'Gradien ruang malam hangat dengan bokeh cahaya keemasan lembut',
        ],
    ];

    /**
     * @return array{bytes: string, width: int, height: int, label: string}
     */
    public function render(string $preset, string $aspect = '16:9'): array
    {
        if (! isset(self::PRESETS[$preset])) {
            throw new RuntimeException("Preset atmosfer tidak dikenal: {$preset}");
        }
        if (! extension_loaded('gd')) {
            throw new RuntimeException('Ekstensi PHP GD diperlukan untuk membuat latar atmosfer.');
        }

        [$w, $h] = match ($aspect) {
            '9:16' => [720, 1280],
            '1:1' => [1024, 1024],
            default => [1280, 720],
        };

        $img = imagecreatetruecolor($w, $h);
        if ($img === false) {
            throw new RuntimeException('Gagal membuat kanvas gambar atmosfer.');
        }
        imagealphablending($img, true);
        imagesavealpha($img, true);

        match ($preset) {
            'sunset_lake' => $this->drawSunsetLake($img, $w, $h),
            'aurora_night' => $this->drawAuroraNight($img, $w, $h),
            'ocean_moon' => $this->drawOceanMoon($img, $w, $h),
            'retro_synth' => $this->drawRetroSynth($img, $w, $h),
            'misty_forest' => $this->drawMistyForest($img, $w, $h),
            'warm_amber' => $this->drawWarmAmber($img, $w, $h),
        };

        ob_start();
        imagepng($img, null, 6);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        return [
            'bytes' => $bytes,
            'width' => $w,
            'height' => $h,
            'label' => self::PRESETS[$preset]['label'],
        ];
    }

    /**
     * @param  list<array{float, array{int, int, int}}>  $stops
     */
    private function fillVerticalGradient(\GdImage $img, int $w, int $h, array $stops): void
    {
        $lastIdx = count($stops) - 1;
        for ($y = 0; $y < $h; $y++) {
            $t = $h > 1 ? ($y / ($h - 1)) : 0.0;
            $c1 = $stops[0][1];
            $c2 = $stops[$lastIdx][1];
            $localT = 0.0;

            for ($i = 0; $i < $lastIdx; $i++) {
                $p1 = $stops[$i][0];
                $p2 = $stops[$i + 1][0];
                if ($t >= $p1 && $t <= $p2) {
                    $c1 = $stops[$i][1];
                    $c2 = $stops[$i + 1][1];
                    $localT = ($p2 - $p1) > 0.0001 ? (($t - $p1) / ($p2 - $p1)) : 0.0;
                    break;
                }
            }

            $r = (int) round($c1[0] + ($c2[0] - $c1[0]) * $localT);
            $g = (int) round($c1[1] + ($c2[1] - $c1[1]) * $localT);
            $b = (int) round($c1[2] + ($c2[2] - $c1[2]) * $localT);
            $col = imagecolorallocate($img, $r, $g, $b);
            imageline($img, 0, $y, $w - 1, $y, $col);
        }
    }

    /**
     * @param  array{int, int, int}  $rgb
     */
    private function drawSoftGlow(\GdImage $img, int $cx, int $cy, int $maxRadius, array $rgb, int $steps = 36, int $peakAlpha = 88): void
    {
        for ($i = $steps; $i >= 1; $i--) {
            $ratio = $i / $steps;
            $rad = max(2, (int) round($maxRadius * $ratio));
            $alpha = (int) round(127 - ($peakAlpha * pow(1 - $ratio, 1.8)));
            $alpha = max(0, min(126, $alpha));
            $col = imagecolorallocatealpha($img, $rgb[0], $rgb[1], $rgb[2], $alpha);
            imagefilledellipse($img, $cx, $cy, $rad * 2, $rad * 2, $col);
        }
    }

    /**
     * @param  array{int, int, int}  $rgb
     */
    private function drawRidge(\GdImage $img, int $w, int $h, float $baseYFrac, float $ampFrac, float $freq, float $phase, array $rgb, int $alpha = 0): void
    {
        $points = [];
        $samples = 48;
        for ($i = 0; $i <= $samples; $i++) {
            $x = (int) round(($i / $samples) * $w);
            $n = sin(($i / $samples) * M_PI * $freq + $phase) * 0.65
                + cos(($i / $samples) * M_PI * ($freq * 2.1) + $phase * 1.4) * 0.35;
            $y = (int) round(($baseYFrac + $n * $ampFrac) * $h);
            $points[] = $x;
            $points[] = $y;
        }
        $points[] = $w;
        $points[] = $h;
        $points[] = 0;
        $points[] = $h;

        $col = $alpha > 0
            ? imagecolorallocatealpha($img, $rgb[0], $rgb[1], $rgb[2], $alpha)
            : imagecolorallocate($img, $rgb[0], $rgb[1], $rgb[2]);
        imagefilledpolygon($img, $points, $col);
    }

    private function drawSunsetLake(\GdImage $img, int $w, int $h): void
    {
        $horizon = (int) round($h * 0.62);
        $this->fillVerticalGradient($img, $w, $h, [
            [0.00, [18, 22, 48]],
            [0.28, [68, 46, 92]],
            [0.50, [184, 88, 92]],
            [0.62, [244, 162, 97]],
            [0.64, [156, 86, 84]],
            [0.82, [46, 42, 74]],
            [1.00, [14, 18, 34]],
        ]);

        // Warm sun above horizon
        $sunX = (int) round($w * 0.50);
        $sunY = (int) round($horizon - $h * 0.04);
        $this->drawSoftGlow($img, $sunX, $sunY, (int) round($w * 0.32), [255, 198, 120], 40, 42);
        $sunCore = imagecolorallocatealpha($img, 255, 228, 178, 18);
        $sunR = (int) round(min($w, $h) * 0.085);
        imagefilledellipse($img, $sunX, $sunY, $sunR * 2, $sunR * 2, $sunCore);

        // Distant mountain silhouette
        $this->drawRidge($img, $w, $h, 0.59, 0.06, 2.2, 0.4, [38, 28, 52], 32);
        $this->drawRidge($img, $w, $h, 0.615, 0.035, 3.1, 1.7, [24, 20, 40], 10);

        // Water shimmer below horizon
        mt_srand(1042);
        for ($i = 0; $i < 90; $i++) {
            $wy = mt_rand($horizon + 4, $h - 8);
            $dist = ($wy - $horizon) / max(1, $h - $horizon);
            $spread = (int) round($w * (0.06 + $dist * 0.28));
            $wx = $sunX + mt_rand(-$spread, $spread);
            $len = mt_rand((int) round($w * 0.02), (int) round($w * 0.11));
            $alpha = (int) round(82 + $dist * 34);
            $col = imagecolorallocatealpha($img, 255, 210, 150, min(124, $alpha));
            imageline($img, (int) ($wx - $len / 2), $wy, (int) ($wx + $len / 2), $wy, $col);
        }
    }

    private function drawAuroraNight(\GdImage $img, int $w, int $h): void
    {
        $this->fillVerticalGradient($img, $w, $h, [
            [0.00, [5, 10, 26]],
            [0.45, [12, 26, 52]],
            [0.78, [16, 44, 62]],
            [1.00, [8, 16, 30]],
        ]);

        // Aurora ribbons
        for ($band = 0; $band < 28; $band++) {
            $t = $band / 27;
            $x = (int) round(($w * 0.08) + $t * ($w * 0.84));
            $y = (int) round(($h * 0.34) + sin($t * 4.2) * ($h * 0.11));
            $rgb = $band % 3 === 0 ? [94, 234, 212] : ($band % 3 === 1 ? [52, 211, 153] : [139, 92, 246]);
            $this->drawSoftGlow($img, $x, $y, (int) round(min($w, $h) * 0.24), $rgb, 18, 20);
        }

        // Subtle stars
        mt_srand(2099);
        for ($i = 0; $i < 130; $i++) {
            $sx = mt_rand(8, $w - 8);
            $sy = mt_rand(8, (int) round($h * 0.68));
            $col = imagecolorallocatealpha($img, 235, 245, 255, mt_rand(35, 95));
            imagesetpixel($img, $sx, $sy, $col);
            if ($i % 5 === 0) {
                imagefilledellipse($img, $sx, $sy, 3, 3, $col);
            }
        }

        $this->drawRidge($img, $w, $h, 0.72, 0.08, 2.6, 1.1, [10, 20, 36], 24);
        $this->drawRidge($img, $w, $h, 0.80, 0.055, 3.8, 2.9, [6, 12, 22], 0);
    }

    private function drawOceanMoon(\GdImage $img, int $w, int $h): void
    {
        $horizon = (int) round($h * 0.56);
        $this->fillVerticalGradient($img, $w, $h, [
            [0.00, [6, 12, 28]],
            [0.42, [17, 36, 68]],
            [0.56, [34, 68, 108]],
            [0.58, [16, 42, 76]],
            [1.00, [5, 16, 36]],
        ]);

        $moonX = (int) round($w * 0.56);
        $moonY = (int) round($h * 0.26);
        $this->drawSoftGlow($img, $moonX, $moonY, (int) round(min($w, $h) * 0.34), [147, 197, 253], 34, 34);
        $moonR = (int) round(min($w, $h) * 0.065);
        $moonCol = imagecolorallocatealpha($img, 236, 246, 255, 12);
        imagefilledellipse($img, $moonX, $moonY, $moonR * 2, $moonR * 2, $moonCol);

        // Stars
        mt_srand(3311);
        for ($i = 0; $i < 95; $i++) {
            $col = imagecolorallocatealpha($img, 220, 238, 255, mt_rand(45, 102));
            imagesetpixel($img, mt_rand(6, $w - 6), mt_rand(6, $horizon - 8), $col);
        }

        // Ocean moonlight ripples
        for ($i = 0; $i < 110; $i++) {
            $wy = mt_rand($horizon + 5, $h - 6);
            $dist = ($wy - $horizon) / max(1, $h - $horizon);
            $spread = (int) round($w * (0.04 + $dist * 0.22));
            $wx = $moonX + mt_rand(-$spread, $spread);
            $len = mt_rand((int) round($w * 0.025), (int) round($w * 0.10));
            $col = imagecolorallocatealpha($img, 191, 224, 255, min(124, (int) round(72 + $dist * 40)));
            imageline($img, (int) ($wx - $len / 2), $wy, (int) ($wx + $len / 2), $wy, $col);
        }
    }

    private function drawRetroSynth(\GdImage $img, int $w, int $h): void
    {
        $horizon = (int) round($h * 0.64);
        $this->fillVerticalGradient($img, $w, $h, [
            [0.00, [17, 10, 42]],
            [0.32, [64, 24, 96]],
            [0.54, [154, 48, 108]],
            [0.64, [238, 122, 92]],
            [0.66, [34, 16, 58]],
            [1.00, [10, 8, 24]],
        ]);

        // Retro glowing sun with soft horizontal Venetian-cut stripes
        $cx = (int) round($w * 0.5);
        $cy = (int) round($horizon - $h * 0.09);
        $sunR = (int) round(min($w, $h) * 0.19);
        $this->drawSoftGlow($img, $cx, $cy, (int) round($sunR * 1.9), [249, 115, 160], 30, 32);

        for ($dy = -$sunR; $dy <= $sunR; $dy++) {
            $py = $cy + $dy;
            if ($py >= $horizon) {
                continue;
            }
            // Retro horizontal cut bands in lower half of the sun
            if ($dy > 0 && (($dy % 16) >= 11)) {
                continue;
            }
            $halfW = (int) round(sqrt(max(0, ($sunR * $sunR) - ($dy * $dy))));
            $t = ($dy + $sunR) / max(1, $sunR * 2);
            $r = (int) round(254 - $t * 20);
            $g = (int) round(215 - $t * 145);
            $b = (int) round(102 + $t * 46);
            $col = imagecolorallocatealpha($img, $r, $g, $b, 14);
            imageline($img, $cx - $halfW, $py, $cx + $halfW, $py, $col);
        }

        // Mountain silhouette
        $this->drawRidge($img, $w, $h, 0.635, 0.055, 3.0, 0.7, [20, 12, 38], 0);

        // Subtle perspective grid on calm floor
        $gridCol = imagecolorallocatealpha($img, 236, 72, 153, 86);
        for ($row = 1; $row <= 8; $row++) {
            $f = pow($row / 8, 1.9);
            $gy = (int) round($horizon + $f * ($h - $horizon));
            imageline($img, 0, $gy, $w - 1, $gy, $gridCol);
        }
        for ($colIdx = -8; $colIdx <= 8; $colIdx++) {
            $xTop = (int) round($w * 0.5 + $colIdx * ($w * 0.04));
            $xBot = (int) round($w * 0.5 + $colIdx * ($w * 0.16));
            imageline($img, $xTop, $horizon, $xBot, $h, $gridCol);
        }
    }

    private function drawMistyForest(\GdImage $img, int $w, int $h): void
    {
        $this->fillVerticalGradient($img, $w, $h, [
            [0.00, [14, 30, 36]],
            [0.35, [34, 68, 72]],
            [0.65, [86, 124, 118]],
            [1.00, [18, 36, 36]],
        ]);

        // Soft dawn glow
        $this->drawSoftGlow($img, (int) round($w * 0.68), (int) round($h * 0.32), (int) round(min($w, $h) * 0.42), [245, 222, 179], 34, 34);

        // Layered misty pine hills
        $this->drawRidge($img, $w, $h, 0.54, 0.06, 2.3, 0.5, [48, 82, 82], 32);
        $this->drawGlowMist($img, $w, $h, 0.60);
        $this->drawRidge($img, $w, $h, 0.66, 0.065, 3.1, 1.9, [26, 54, 52], 18);
        $this->drawGlowMist($img, $w, $h, 0.75);
        $this->drawRidge($img, $w, $h, 0.80, 0.055, 4.2, 3.3, [12, 28, 28], 0);
    }

    private function drawGlowMist(\GdImage $img, int $w, int $h, float $yFrac): void
    {
        $cy = (int) round($h * $yFrac);
        $bandH = (int) round($h * 0.12);
        for ($dy = -$bandH; $dy <= $bandH; $dy++) {
            $alpha = (int) round(98 + (abs($dy) / max(1, $bandH)) * 27);
            $col = imagecolorallocatealpha($img, 210, 228, 224, min(126, $alpha));
            imageline($img, 0, $cy + $dy, $w - 1, $cy + $dy, $col);
        }
    }

    private function drawWarmAmber(\GdImage $img, int $w, int $h): void
    {
        $this->fillVerticalGradient($img, $w, $h, [
            [0.00, [18, 12, 14]],
            [0.48, [46, 26, 22]],
            [1.00, [14, 10, 12]],
        ]);

        $this->drawSoftGlow($img, (int) round($w * 0.5), (int) round($h * 0.48), (int) round(max($w, $h) * 0.45), [217, 119, 6], 36, 30);

        mt_srand(7741);
        for ($i = 0; $i < 34; $i++) {
            $bx = mt_rand((int) round($w * 0.08), (int) round($w * 0.92));
            $by = mt_rand((int) round($h * 0.10), (int) round($h * 0.88));
            $br = mt_rand((int) round(min($w, $h) * 0.03), (int) round(min($w, $h) * 0.11));
            $rgb = $i % 3 === 0 ? [251, 191, 36] : ($i % 3 === 1 ? [245, 158, 11] : [253, 224, 150]);
            $this->drawSoftGlow($img, $bx, $by, $br, $rgb, 14, mt_rand(14, 30));
        }
    }
}
