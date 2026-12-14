<?php

declare(strict_types=1);

namespace App\Enums;

enum ProjectType: string
{
    case Video = 'video';
    case Motion = 'motion';
    case Voice = 'voice';
    case Visualizer = 'visualizer';
    case Podcast = 'podcast';
    case Ad = 'ad';
}
