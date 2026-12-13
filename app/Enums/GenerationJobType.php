<?php

declare(strict_types=1);

namespace App\Enums;

enum GenerationJobType: string
{
    case Angles = 'angles';
    case Script = 'script';
    case Tts = 'tts';
    case Image = 'image';
    case Video = 'video';
    case TranslatePrompt = 'translate_prompt';
    case MotionScript = 'motion_script';
    case MotionPlan = 'motion_plan';
    case VoiceScript = 'voice_script';
    case PodcastScript = 'podcast_script';
}
