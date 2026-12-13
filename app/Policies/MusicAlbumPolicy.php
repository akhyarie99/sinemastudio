<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\MusicAlbum;
use App\Models\User;

class MusicAlbumPolicy
{
    public function view(User $user, MusicAlbum $album): bool
    {
        return $user->id === $album->user_id;
    }

    public function update(User $user, MusicAlbum $album): bool
    {
        return $user->id === $album->user_id;
    }

    public function delete(User $user, MusicAlbum $album): bool
    {
        return $user->id === $album->user_id;
    }
}
