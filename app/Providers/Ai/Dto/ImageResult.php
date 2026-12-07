<?php

declare(strict_types=1);

namespace App\Providers\Ai\Dto;

final readonly class ImageResult
{
    public function __construct(
        public string $bytes,
        public string $mime,
        public int $width,
        public int $height,
        public string $extension = 'png',
    ) {
    }
}
