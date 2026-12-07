<?php

declare(strict_types=1);

namespace App\Enums;

enum AssetKind: string
{
    case Image = 'image';
    case Audio = 'audio';
    case Video = 'video';
    case Logo = 'logo';
    case Ref = 'ref';
    case Bgm = 'bgm';
    case Render = 'render';
}
