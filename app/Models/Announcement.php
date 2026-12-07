<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Announcement extends Model
{
    protected $fillable = [
        'version',
        'title',
        'body_md',
        'cta',
        'is_active',
        'published_at',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'cta' => 'array',
            'is_active' => 'boolean',
            'published_at' => 'datetime',
        ];
    }
}
