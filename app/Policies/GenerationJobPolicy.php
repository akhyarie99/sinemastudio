<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\GenerationJob;
use App\Models\User;

final class GenerationJobPolicy
{
    public function view(User $user, GenerationJob $job): bool
    {
        return $job->user_id === $user->id;
    }
}
