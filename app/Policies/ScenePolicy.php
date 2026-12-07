<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Scene;
use App\Models\User;

final class ScenePolicy
{
    public function view(User $user, Scene $scene): bool
    {
        return $scene->project->user_id === $user->id;
    }

    public function update(User $user, Scene $scene): bool
    {
        return $scene->project->user_id === $user->id;
    }
}
