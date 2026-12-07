<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $version
 * @property string $title
 * @property string $body_md
 * @property array{label?: string, action?: string}|null $cta
 * @property bool $is_active
 * @property \Illuminate\Support\Carbon|null $published_at
 */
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
