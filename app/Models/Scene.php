<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $project_id
 * @property int $position
 * @property string $title
 * @property string $narration
 * @property string|null $emotion_note
 * @property int|null $voice_asset_id
 * @property int|null $voice_duration_ms
 * @property string $voice_status
 * @property string|null $last_error
 */
class Scene extends Model
{
    protected $fillable = [
        'project_id',
        'position',
        'title',
        'narration',
        'emotion_note',
        'voice_asset_id',
        'voice_duration_ms',
        'voice_status',
        'last_error',
    ];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'voice_asset_id' => 'integer',
            'voice_duration_ms' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return BelongsTo<Asset, $this>
     */
    public function voiceAsset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'voice_asset_id');
    }

    /**
     * @return HasMany<Shot, $this>
     */
    public function shots(): HasMany
    {
        return $this->hasMany(Shot::class)->orderBy('position');
    }
}
