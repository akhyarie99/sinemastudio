<?php

declare(strict_types=1);

namespace App\Providers\Ai\Contracts;

use App\Models\UserApiKey;
use App\Providers\Ai\Dto\ImageResult;

interface ImageProvider
{
    public function generate(string $promptEn, string $aspect, ?string $refImageUrl, ?UserApiKey $key): ImageResult;
}
