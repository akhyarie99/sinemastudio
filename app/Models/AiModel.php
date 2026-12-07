<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AiModelKind;
use Illuminate\Database\Eloquent\Model;

class AiModel extends Model
{
    protected $fillable = [
        'slug',
        'kind',
        'provider',
        'provider_model',
        'label',
        'note',
        'credit_cost',
        'duration_sec',
        'is_default',
        'is_active',
        'params',
    ];

    protected function casts(): array
    {
        return [
            'kind' => AiModelKind::class,
            'credit_cost' => 'integer',
            'duration_sec' => 'integer',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
            'params' => 'array',
        ];
    }
}
