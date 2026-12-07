<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $project_id
 * @property array<string, mixed> $plan
 * @property int|null $audio_asset_id
 * @property int|null $audio_duration_ms
 * @property list<string>|null $auto_fix_log
 * @property int $version
 */
class MotionPlan extends Model
{
    protected $fillable = [
        'project_id',
        'plan',
        'audio_asset_id',
        'audio_duration_ms',
        'auto_fix_log',
        'version',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'plan' => 'array',
            'audio_duration_ms' => 'integer',
            'auto_fix_log' => 'array',
            'version' => 'integer',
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
    public function audioAsset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'audio_asset_id');
    }
}
