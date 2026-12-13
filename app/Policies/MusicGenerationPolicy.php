<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\MusicGeneration;
use App\Models\User;

class MusicGenerationPolicy
{
    public function view(User $user, MusicGeneration $generation): bool
    {
        return $user->id === $generation->user_id;
    }

    public function update(User $user, MusicGeneration $generation): bool
    {
        return $user->id === $generation->user_id;
    }

    public function delete(User $user, MusicGeneration $generation): bool
    {
        return $user->id === $generation->user_id;
    }
}
