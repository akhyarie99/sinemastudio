<?php

declare(strict_types=1);

namespace App\Enums;

enum ProjectStatus: string
{
    case Draft = 'draft';
    case Scripted = 'scripted';
    case Assets = 'assets';
    case Rendered = 'rendered';
}
