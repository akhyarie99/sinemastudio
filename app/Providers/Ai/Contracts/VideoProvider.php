<?php

declare(strict_types=1);

namespace App\Providers\Ai\Contracts;

use App\Providers\Ai\Dto\VideoStatus;

interface VideoProvider
{
    public function submit(string $imageUrl, string $promptEn, string $model, int $seconds, string $aspect): string;

    public function poll(string $taskId): VideoStatus;
}
