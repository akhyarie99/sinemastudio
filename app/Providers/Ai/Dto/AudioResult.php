<?php

declare(strict_types=1);

namespace App\Providers\Ai\Dto;

final readonly class AudioResult
{
    public function __construct(
        public string $bytes,
        public string $mime,
        public int $durationMs,
        public string $extension = 'wav',
    ) {
    }
}
