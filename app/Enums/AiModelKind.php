<?php

declare(strict_types=1);

namespace App\Enums;

enum AiModelKind: string
{
    case Text = 'text';
    case Tts = 'tts';
    case Image = 'image';
    case Video = 'video';
}
