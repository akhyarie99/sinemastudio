<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\CreditPackage;
use Illuminate\Database\Seeder;

class CreditPackageSeeder extends Seeder
{
    public function run(): void
    {
        $packages = [
            [
                'slug' => 'starter',
                'name' => 'Paket Starter',
                'credits' => 250,
                'price_idr' => 44000,
                'badge' => null,
                'perks' => ['Cocok untuk uji coba Gambar Pro & Render ekstra', 'Kredit berlaku selamanya tanpa kedaluwarsa'],
            ],
            [
                'slug' => 'kreator',
                'name' => 'Paket Kreator',
                'credits' => 500,
                'price_idr' => 88000,
                'badge' => 'Populer',
                'perks' => ['Ideal untuk channel rutin 3–5 video/minggu', 'Mendukung Image-to-Video & Gambar Pro', 'Kredit berlaku selamanya'],
            ],
            [
                'slug' => 'studio-pro',
                'name' => 'Paket Studio Pro',
                'credits' => 1000,
                'price_idr' => 176000,
                'badge' => 'Channel Aktif',
                'perks' => ['Produksi harian tanpa khawatir kuota render', 'Kombinasi fleksibel Gambar Pro & Klip Video AI', 'Kredit berlaku selamanya'],
            ],
            [
                'slug' => 'agensi',
                'name' => 'Paket Agensi',
                'credits' => 2500,
                'price_idr' => 440000,
                'badge' => 'Produksi Massal',
                'perks' => ['Dirancang untuk tim & agensi multi-channel', 'Stok kredit besar untuk Image-to-Video', 'Kredit berlaku selamanya'],
            ],
        ];

        foreach ($packages as $index => $package) {
            CreditPackage::query()->updateOrCreate(
                ['slug' => $package['slug']],
                array_merge($package, ['sort' => $index + 1, 'is_active' => true])
            );
        }
    }
}
