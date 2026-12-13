<?php

declare(strict_types=1);

namespace App\Enums;

enum AssetSource: string
{
    case Cloudflare = 'cloudflare';
    case Kie = 'kie';
    case Upload = 'upload';
    case Tts = 'tts';
    case External = 'external';
    case Mugen = 'mugen';
}
