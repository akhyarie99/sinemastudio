<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\OverlayEffect;
use Illuminate\Database\Seeder;

class OverlayEffectSeeder extends Seeder
{
    public function run(): void
    {
        $overlays = [
            ['none', 'Tanpa Overlay', ['particle' => null]],
            ['dust_bokeh', 'Partikel Debu & Bokeh', ['particle' => 'dust_bokeh', 'density' => 28]],
            ['light_flare', 'Kilau Cahaya / Flare', ['particle' => 'light_flare', 'intensity' => 0.35]],
            ['rain_embers', 'Rintik Hujan & Bara', ['particle' => 'rain_embers', 'density' => 40]],
            ['snow', 'Salju', ['particle' => 'snow', 'density' => 45]],
            ['fireflies', 'Kunang-kunang', ['particle' => 'fireflies', 'density' => 22]],
        ];

        foreach ($overlays as [$slug, $name, $params]) {
            OverlayEffect::query()->updateOrCreate(
                ['slug' => $slug],
                ['name' => $name, 'params' => $params]
            );
        }
    }
}
