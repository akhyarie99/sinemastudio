<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VisualStyle extends Model
{
    protected $fillable = [
        'slug',
        'name',
        'icon',
        'description',
        'prompt_suffix',
        'thumbnail_suffix',
        'is_active',
        'sort',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sort' => 'integer',
        ];
    }
}
