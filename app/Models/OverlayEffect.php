<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OverlayEffect extends Model
{
    protected $fillable = [
        'slug',
        'name',
        'params',
    ];

    protected function casts(): array
    {
        return [
            'params' => 'array',
        ];
    }
}
