<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use App\Models\UserApiKey;

final class UserApiKeyPolicy
{
    public function view(User $user, UserApiKey $apiKey): bool
    {
        return $apiKey->user_id === $user->id;
    }

    public function delete(User $user, UserApiKey $apiKey): bool
    {
        return $apiKey->user_id === $user->id;
    }

    public function test(User $user, UserApiKey $apiKey): bool
    {
        return $apiKey->user_id === $user->id;
    }
}
