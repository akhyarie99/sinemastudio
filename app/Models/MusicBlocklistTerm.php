<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $term
 * @property string $type
 * @property string $action
 * @property bool $is_active
 */
class MusicBlocklistTerm extends Model
{
    use HasFactory;

    protected $fillable = [
        'term',
        'type',
        'action',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }
}
