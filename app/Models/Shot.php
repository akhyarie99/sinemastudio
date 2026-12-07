<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $scene_id
 * @property int $position
 * @property string $title
 * @property string $image_prompt
 * @property string|null $image_prompt_en
 * @property string|null $video_prompt
 * @property int|null $image_asset_id
 * @property int|null $video_asset_id
 * @property int|null $user_asset_id
 * @property string $image_status
 * @property string $video_status
 * @property string $camera_effect
 * @property string $overlay_effect
 * @property int|null $duration_ms
 * @property string|null $last_error
 */
class Shot extends Model
{
    protected $fillable = [
        'scene_id',
        'position',
        'title',
        'image_prompt',
        'image_prompt_en',
        'video_prompt',
        'image_asset_id',
        'video_asset_id',
        'user_asset_id',
        'image_status',
        'video_status',
        'camera_effect',
        'overlay_effect',
        'duration_ms',
        'last_error',
    ];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'image_asset_id' => 'integer',
            'video_asset_id' => 'integer',
            'user_asset_id' => 'integer',
            'duration_ms' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Scene, $this>
     */
    public function scene(): BelongsTo
    {
        return $this->belongsTo(Scene::class);
    }

    /**
     * @return BelongsTo<Asset, $this>
     */
    public function imageAsset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'image_asset_id');
    }

    /**
     * @return BelongsTo<Asset, $this>
     */
    public function videoAsset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'video_asset_id');
    }

    /**
     * @return BelongsTo<Asset, $this>
     */
    public function userAsset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'user_asset_id');
    }
}
