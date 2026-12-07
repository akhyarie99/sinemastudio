<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CreditPackage extends Model
{
    protected $fillable = [
        'slug',
        'name',
        'credits',
        'price_idr',
        'badge',
        'perks',
        'sort',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'credits' => 'integer',
            'price_idr' => 'integer',
            'perks' => 'array',
            'sort' => 'integer',
            'is_active' => 'boolean',
        ];
    }
}
