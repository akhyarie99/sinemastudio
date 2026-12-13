<?php

declare(strict_types=1);

it('has valid PWA manifest, icons, offline page, and service worker in public/', function () {
    $manifestPath = public_path('manifest.webmanifest');
    expect(file_exists($manifestPath))->toBeTrue();

    $manifest = json_decode((string) file_get_contents($manifestPath), true);
    expect($manifest)->toBeArray()
        ->and($manifest['name'])->toBe('Studio Produksi')
        ->and($manifest['display'])->toBe('standalone')
        ->and($manifest['start_url'])->toBe('/dashboard');

    expect(file_exists(public_path('sw.js')))->toBeTrue()
        ->and(file_exists(public_path('offline.html')))->toBeTrue()
        ->and(file_exists(public_path('icons/icon.svg')))->toBeTrue()
        ->and(file_exists(public_path('icons/icon-192.png')))->toBeTrue()
        ->and(file_exists(public_path('icons/icon-512.png')))->toBeTrue()
        ->and(file_exists(public_path('icons/apple-touch-icon.png')))->toBeTrue();
});
