<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $name
 * @property string $styles
 * @property string|null $description
 * @property bool $is_instrumental_default
 * @property bool $is_active
 * @property int $sort_order
 */
class MusicStylePreset extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'styles',
        'description',
        'is_instrumental_default',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'is_instrumental_default' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }
}
