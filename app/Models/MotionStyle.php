<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MotionStyle extends Model
{
    protected $fillable = [
        'slug',
        'name',
        'tagline',
        'description',
        'sample_image_path',
        'renderer',
        'director_prompt',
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
