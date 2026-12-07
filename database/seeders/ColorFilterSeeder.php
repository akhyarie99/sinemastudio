<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\ColorFilter;
use Illuminate\Database\Seeder;

class ColorFilterSeeder extends Seeder
{
    public function run(): void
    {
        $filters = [
            ['cinematic_contrast', 'Sinematik Kontras Tinggi', ['contrast' => 1.14, 'saturate' => 1.08, 'brightness' => 0.98]],
            ['warm_gold', 'Hangat Keemasan', ['sepia' => 0.18, 'saturate' => 1.15, 'brightness' => 1.03]],
            ['cool_teal', 'Dingin Teal', ['hueRotate' => -8, 'saturate' => 0.92, 'contrast' => 1.08]],
            ['vintage_sepia', 'Vintage Sepia', ['sepia' => 0.55, 'contrast' => 1.05, 'brightness' => 0.95]],
            ['mono_noir', 'Hitam Putih Noir', ['grayscale' => 1.0, 'contrast' => 1.25]],
            ['natural', 'Natural (Tanpa Filter)', ['contrast' => 1.0, 'saturate' => 1.0, 'brightness' => 1.0]],
        ];

        foreach ($filters as [$slug, $name, $params]) {
            ColorFilter::query()->updateOrCreate(
                ['slug' => $slug],
                ['name' => $name, 'params' => $params]
            );
        }
    }
}
