<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BgmTrack extends Model
{
    protected $fillable = [
        'slug',
        'name',
        'mood',
        'niche_slugs',
        'file_path',
        'duration_sec',
        'license',
    ];

    protected function casts(): array
    {
        return [
            'niche_slugs' => 'array',
            'duration_sec' => 'integer',
        ];
    }
}
