<?php

declare(strict_types=1);

namespace App\Enums;

enum ScheduleStatus: string
{
    case Active = 'active';
    case Paused = 'paused';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
}
