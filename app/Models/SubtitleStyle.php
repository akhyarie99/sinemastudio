<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SubtitleStyle extends Model
{
    protected $fillable = [
        'slug',
        'name',
        'badge',
        'description',
        'css',
        'canvas',
        'sort',
    ];

    protected function casts(): array
    {
        return [
            'css' => 'array',
            'canvas' => 'array',
            'sort' => 'integer',
        ];
    }
}
