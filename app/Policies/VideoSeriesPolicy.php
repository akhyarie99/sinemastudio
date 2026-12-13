<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use App\Models\VideoSeries;

final class VideoSeriesPolicy
{
    public function view(User $user, VideoSeries $series): bool
    {
        return $series->user_id === $user->id;
    }

    public function update(User $user, VideoSeries $series): bool
    {
        return $series->user_id === $user->id;
    }

    public function delete(User $user, VideoSeries $series): bool
    {
        return $series->user_id === $user->id;
    }
}
