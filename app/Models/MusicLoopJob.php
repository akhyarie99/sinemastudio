<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $uuid
 * @property int $user_id
 * @property string $title
 * @property string $source_mode
 * @property string $status
 * @property int $progress
 * @property string|null $stage_message
 * @property int $target_duration_minutes
 * @property string $render_profile
 * @property array<string, mixed>|null $config
 * @property int|null $output_asset_id
 * @property int|null $output_size_bytes
 * @property int|null $output_duration_seconds
 * @property string|null $drive_file_id
 * @property string|null $drive_web_url
 * @property \Illuminate\Support\Carbon|null $auto_purged_from_vps_at
 * @property string|null $error_message
 * @property \Illuminate\Support\Carbon|null $started_at
 * @property \Illuminate\Support\Carbon|null $completed_at
 */
class MusicLoopJob extends Model
{
    protected $fillable = [
        'uuid',
        'user_id',
        'title',
        'source_mode',
        'status',
        'progress',
        'stage_message',
        'target_duration_minutes',
        'render_profile',
        'config',
        'output_asset_id',
        'output_size_bytes',
        'output_duration_seconds',
        'drive_file_id',
        'drive_web_url',
        'auto_purged_from_vps_at',
        'error_message',
        'started_at',
        'completed_at',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $job): void {
            if (empty($job->uuid)) {
                $job->uuid = (string) Str::uuid();
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'progress' => 'integer',
            'target_duration_minutes' => 'integer',
            'config' => 'array',
            'output_size_bytes' => 'integer',
            'output_duration_seconds' => 'integer',
            'auto_purged_from_vps_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Asset, $this>
     */
    public function outputAsset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'output_asset_id');
    }
}
