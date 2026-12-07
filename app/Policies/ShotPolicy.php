<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Shot;
use App\Models\User;

final class ShotPolicy
{
    public function view(User $user, Shot $shot): bool
    {
        return $shot->scene->project->user_id === $user->id;
    }

    public function update(User $user, Shot $shot): bool
    {
        return $shot->scene->project->user_id === $user->id;
    }
}
