<?php

declare(strict_types=1);

namespace App\Providers\Ai\Dto;

final readonly class VideoStatus
{
    public function __construct(
        public string $state, // queued | running | succeeded | failed
        public ?string $videoUrl = null,
        public ?string $errorMessage = null,
    ) {
    }
}
