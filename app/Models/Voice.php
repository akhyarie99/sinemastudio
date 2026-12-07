<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Voice extends Model
{
    protected $fillable = [
        'slug',
        'display_name',
        'persona',
        'category',
        'gender',
        'provider',
        'provider_voice',
        'style_prompt',
        'sample_audio_path',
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
