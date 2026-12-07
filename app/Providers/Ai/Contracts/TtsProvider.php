<?php

declare(strict_types=1);

namespace App\Providers\Ai\Contracts;

use App\Models\UserApiKey;
use App\Models\Voice;
use App\Providers\Ai\Dto\AudioResult;

interface TtsProvider
{
    public function synthesize(string $text, Voice $voice, ?string $styleNote, string $langCode, UserApiKey $key): AudioResult;
}
