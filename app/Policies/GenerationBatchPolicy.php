<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\GenerationBatch;
use App\Models\User;

final class GenerationBatchPolicy
{
    public function view(User $user, GenerationBatch $batch): bool
    {
        return $batch->user_id === $user->id;
    }

    public function update(User $user, GenerationBatch $batch): bool
    {
        return $batch->user_id === $user->id;
    }
}
