<?php

declare(strict_types=1);

namespace App\Providers\Ai\Contracts;

use App\Models\UserApiKey;

interface TextProvider
{
    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    public function generateJson(string $system, string $user, array $schema, UserApiKey $key): array;
}
