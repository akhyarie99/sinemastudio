<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Asset;
use App\Models\User;

final class AssetPolicy
{
    public function view(User $user, Asset $asset): bool
    {
        return $asset->user_id === $user->id;
    }

    public function delete(User $user, Asset $asset): bool
    {
        return $asset->user_id === $user->id;
    }
}
