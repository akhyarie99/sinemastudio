<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Niche extends Model
{
    protected $fillable = [
        'slug',
        'name',
        'description',
        'icon',
        'badge',
        'sort',
        'is_active',
        'system_prompt',
        'example_topics',
    ];

    protected function casts(): array
    {
        return [
            'sort' => 'integer',
            'is_active' => 'boolean',
            'example_topics' => 'array',
        ];
    }
}
