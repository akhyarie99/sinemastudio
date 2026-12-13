<?php

declare(strict_types=1);

namespace App\Enums;

enum CreditReason: string
{
    case Signup = 'signup';
    case Topup = 'topup';
    case ImagePro = 'image_pro';
    case VideoAi = 'video_ai';
    case RenderExtra = 'render_extra';
    case RenderGuarantee = 'render_guarantee';
    case Refund = 'refund';
    case AdminAdjust = 'admin_adjust';
    case MusicGenerate = 'music_generate';
}
