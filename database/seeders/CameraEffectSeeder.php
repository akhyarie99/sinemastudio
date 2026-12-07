<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\CameraEffect;
use Illuminate\Database\Seeder;

class CameraEffectSeeder extends Seeder
{
    public function run(): void
    {
        $effects = [
            ['zoom_in', 'Zoom In', ['type' => 'zoom', 'from' => 1.0, 'to' => 1.15, 'speed' => 1.0]],
            ['zoom_out', 'Zoom Out', ['type' => 'zoom', 'from' => 1.15, 'to' => 1.0, 'speed' => 1.0]],
            ['pan_left', 'Pan Kiri', ['type' => 'pan', 'dx' => -0.06, 'dy' => 0.0, 'speed' => 1.0]],
            ['pan_right', 'Pan Kanan', ['type' => 'pan', 'dx' => 0.06, 'dy' => 0.0, 'speed' => 1.0]],
            ['tilt_up', 'Tilt Atas', ['type' => 'tilt', 'dx' => 0.0, 'dy' => -0.06, 'speed' => 1.0]],
            ['tilt_up_fast', 'Tilt Atas (Cepat)', ['type' => 'tilt', 'dx' => 0.0, 'dy' => -0.06, 'speed' => 1.5]],
            ['tilt_down', 'Tilt Bawah', ['type' => 'tilt', 'dx' => 0.0, 'dy' => 0.06, 'speed' => 1.0]],
            ['static', 'Diam', ['type' => 'static', 'speed' => 0.0]],
        ];

        foreach ($effects as [$slug, $name, $params]) {
            CameraEffect::query()->updateOrCreate(
                ['slug' => $slug],
                ['name' => $name, 'params' => $params]
            );
        }
    }
}
