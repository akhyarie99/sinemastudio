<?php

declare(strict_types=1);

namespace App\Enums;

enum ScheduleItemStatus: string
{
    case Pending = 'pending';
    case Generating = 'generating';
    case QaChecking = 'qa_checking';
    case AwaitingReview = 'awaiting_review';
    case AwaitingQuota = 'awaiting_quota';
    case Rendering = 'rendering';
    case Ready = 'ready';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
}
