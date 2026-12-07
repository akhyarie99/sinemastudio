<?php

declare(strict_types=1);

namespace App\Enums;

enum ApiKeyProvider: string
{
    case Gemini = 'gemini';
    case Cloudflare = 'cloudflare';
}
