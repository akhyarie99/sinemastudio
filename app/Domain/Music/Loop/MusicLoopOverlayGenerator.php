<?php

declare(strict_types=1);

namespace App\Domain\Music\Loop;

use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Generates and caches seamless RGBA transparent PNG tiles for built-in relaxation overlays
 * (rain, smoke, drifting clouds, twinkling stars, floating fireflies).
 */
final class MusicLoopOverlayGenerator
{
    public const PRESETS = ['rain', 'smoke', 'clouds', 'stars', 'fireflies'];

    /**
     * @return array{path: string, tile_w: int, tile_h: int, base_w: int, base_h: int, crop_expr: string}
     */
    public function ensureOverlayTile(string $preset, int $width, int $height): array
    {
        if (! in_array($preset, self::PRESETS, true)) {
            throw new RuntimeException("Preset overlay tidak dikenal: {$preset}");
        }

        if (! extension_loaded('gd')) {
            throw new RuntimeException('Ekstensi PHP GD diperlukan untuk membuat overlay grafis.');
        }

        $dir = storage_path('app/private/loop_overlays');
        File::ensureDirectoryExists($dir);

        // Use compact base tile dimensions (640x360 / 360x640 / 480x480) for low memory & fast scaling
        $baseW = $width > $height ? 640 : ($height > $width ? 360 : 480);
        $baseH = $width > $height ? 360 : ($height > $width ? 640 : 480);

        [$tileW, $tileH, $cropExpr] = match ($preset) {
            'rain' => [$baseW, $baseH * 2, sprintf('%d:%d:0:mod(t*480\\,%d)', $baseW, $baseH, $baseH)],
            'smoke' => [$baseW, $baseH * 2, sprintf('%d:%d:0:%d-mod(t*24\\,%d)', $baseW, $baseH, $baseH, $baseH)],
            'clouds' => [$baseW * 2, $baseH, sprintf('%d:%d:mod(t*16\\,%d):0', $baseW, $baseH, $baseW)],
            'stars' => [$baseW * 2, $baseH * 2, sprintf('%d:%d:mod(t*6\\,%d):mod(t*3\\,%d)', $baseW, $baseH, $baseW, $baseH)],
            'fireflies' => [$baseW * 2, $baseH * 2, sprintf('%d:%d:mod(t*12\\,%d):%d-mod(t*16\\,%d)', $baseW, $baseH, $baseW, $baseH, $baseH)],
        };

        $file = "{$dir}/{$preset}_{$baseW}x{$baseH}_v2.png";
        if (! is_file($file)) {
            $this->renderTile($preset, $file, $baseW, $baseH, $tileW, $tileH);
        }

        return [
            'path' => $file,
            'tile_w' => $tileW,
            'tile_h' => $tileH,
            'base_w' => $baseW,
            'base_h' => $baseH,
            'crop_expr' => $cropExpr,
        ];
    }

    private function renderTile(string $preset, string $outPath, int $w, int $h, int $tileW, int $tileH): void
    {
        $img = imagecreatetruecolor($tileW, $tileH);
        if ($img === false) {
            throw new RuntimeException("Gagal menginisialisasi kanvas GD untuk overlay {$preset}.");
        }

        imagealphablending($img, false);
        imagesavealpha($img, true);
        $transparent = imagecolorallocatealpha($img, 0, 0, 0, 127);
        imagefill($img, 0, 0, $transparent);
        imagealphablending($img, true);

        mt_srand(crc32("studioproduksi_overlay_{$preset}_{$w}_{$h}"));

        match ($preset) {
            'rain' => $this->drawRain($img, $w, $h),
            'smoke' => $this->drawSmoke($img, $w, $h),
            'clouds' => $this->drawClouds($img, $w, $h),
            'stars' => $this->drawStars($img, $w, $h),
            'fireflies' => $this->drawFireflies($img, $w, $h),
        };

        imagepng($img, $outPath, 6);
        imagedestroy($img);
    }

    private function drawRain(\GdImage $img, int $w, int $h): void
    {
        $count = (int) max(140, round(($w * $h) / 5200));
        for ($i = 0; $i < $count; $i++) {
            $x = mt_rand(0, $w - 1);
            $y = mt_rand(0, $h - 1);
            $len = mt_rand(16, 44);
            $dx = (int) round($len * 0.16);
            $alpha = mt_rand(68, 102); // subtle translucent rain streaks
            $col = imagecolorallocatealpha($img, 205, 228, 255, $alpha);

            // Draw wrapped vertically across both tiles for seamless scrolling
            foreach ([0, $h] as $oy) {
                imageline($img, $x, $y + $oy, $x - $dx, $y + $oy + $len, $col);
                if ($i % 3 === 0) {
                    imageline($img, $x + 1, $y + $oy, $x - $dx + 1, $y + $oy + $len, $col);
                }
            }
        }
    }

    private function drawSmoke(\GdImage $img, int $w, int $h): void
    {
        $puffs = 42;
        for ($i = 0; $i < $puffs; $i++) {
            $cx = mt_rand(0, $w - 1);
            $cy = mt_rand(0, $h - 1);
            $rad = mt_rand((int) round($w * 0.08), (int) round($w * 0.22));

            foreach ([0, $h] as $oy) {
                for ($step = 4; $step >= 1; $step--) {
                    $r = (int) round($rad * ($step / 4));
                    $col = imagecolorallocatealpha($img, 225, 232, 244, 121);
                    imagefilledellipse($img, $cx, $cy + $oy, $r * 2, (int) round($r * 1.15), $col);
                }
            }
        }
    }

    private function drawClouds(\GdImage $img, int $w, int $h): void
    {
        $clusters = 18;
        for ($i = 0; $i < $clusters; $i++) {
            $cx = mt_rand(0, $w - 1);
            $cy = mt_rand((int) round($h * 0.05), (int) round($h * 0.48));
            $baseR = mt_rand((int) round($w * 0.05), (int) round($w * 0.14));

            for ($b = 0; $b < 4; $b++) {
                $bx = $cx + mt_rand(-$baseR, $baseR);
                $by = $cy + mt_rand((int) (-$baseR * 0.35), (int) ($baseR * 0.35));
                $r = (int) round($baseR * (mt_rand(65, 110) / 100));

                foreach ([-$w, 0, $w, $w * 2] as $ox) {
                    $drawX = $bx + $ox;
                    if ($drawX + $r < 0 || $drawX - $r > $w * 2) {
                        continue;
                    }
                    $outer = imagecolorallocatealpha($img, 240, 246, 255, 120);
                    $inner = imagecolorallocatealpha($img, 250, 252, 255, 114);
                    imagefilledellipse($img, $drawX, $by, $r * 2, (int) round($r * 1.05), $outer);
                    imagefilledellipse($img, $drawX, $by, (int) round($r * 1.15), (int) round($r * 0.65), $inner);
                }
            }
        }
    }

    private function drawStars(\GdImage $img, int $w, int $h): void
    {
        $count = (int) max(90, round(($w * $h) / 9500));
        for ($i = 0; $i < $count; $i++) {
            $x = mt_rand(4, $w - 5);
            $y = mt_rand(4, (int) round($h * 0.78));
            $sz = mt_rand(1, 3);
            $warm = $i % 4 === 0;
            $r = $warm ? 255 : 230;
            $g = $warm ? 242 : 240;
            $b = $warm ? 195 : 255;

            $halo = imagecolorallocatealpha($img, $r, $g, $b, 102);
            $core = imagecolorallocatealpha($img, $r, $g, $b, mt_rand(20, 62));

            foreach ([0, $w] as $ox) {
                foreach ([0, $h] as $oy) {
                    imagefilledellipse($img, $x + $ox, $y + $oy, $sz * 5, $sz * 5, $halo);
                    imagefilledellipse($img, $x + $ox, $y + $oy, $sz * 2, $sz * 2, $core);
                    if ($sz >= 3) {
                        imageline($img, $x + $ox - 6, $y + $oy, $x + $ox + 6, $y + $oy, $halo);
                        imageline($img, $x + $ox, $y + $oy - 6, $x + $ox, $y + $oy + 6, $halo);
                    }
                }
            }
        }
    }

    private function drawFireflies(\GdImage $img, int $w, int $h): void
    {
        $count = 46;
        for ($i = 0; $i < $count; $i++) {
            $x = mt_rand(12, $w - 12);
            $y = mt_rand((int) round($h * 0.25), $h - 12);
            $sz = mt_rand(3, 6);
            $r = $i % 2 === 0 ? 235 : 195;
            $g = 255;
            $b = $i % 2 === 0 ? 110 : 145;

            $halo1 = imagecolorallocatealpha($img, $r, $g, $b, 114);
            $halo2 = imagecolorallocatealpha($img, $r, $g, $b, 92);
            $core = imagecolorallocatealpha($img, 255, 255, 210, 24);

            foreach ([0, $w] as $ox) {
                foreach ([0, $h] as $oy) {
                    imagefilledellipse($img, $x + $ox, $y + $oy, $sz * 7, $sz * 7, $halo1);
                    imagefilledellipse($img, $x + $ox, $y + $oy, $sz * 3, $sz * 3, $halo2);
                    imagefilledellipse($img, $x + $ox, $y + $oy, $sz, $sz, $core);
                }
            }
        }
    }
}
