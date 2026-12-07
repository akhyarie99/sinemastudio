<?php

declare(strict_types=1);

namespace App\Enums;

enum ApiKeyStatus: string
{
    case Valid = 'valid';
    case Invalid = 'invalid';
    case Cooldown = 'cooldown';
    case Disabled = 'disabled';
}
