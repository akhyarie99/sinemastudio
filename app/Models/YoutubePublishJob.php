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
 * @property int $youtube_channel_id
 * @property string $source_type
 * @property int|null $source_id
 * @property int $video_asset_id
 * @property int|null $thumbnail_asset_id
 * @property string|null $playlist_title
 * @property string $title
 * @property string|null $description
 * @property array<int, string>|null $tags
 * @property string $category_id
 * @property string $default_language
 * @property string $privacy_status
 * @property \Illuminate\Support\Carbon|null $publish_at
 * @property \Illuminate\Support\Carbon $upload_trigger_at
 * @property string $status
 * @property int $progress
 * @property string|null $youtube_video_id
 * @property string|null $youtube_url
 * @property string|null $effective_privacy
 * @property string|null $error_message
 * @property int $retry_count
 * @property \Illuminate\Support\Carbon|null $started_at
 * @property \Illuminate\Support\Carbon|null $uploaded_at
 */
class YoutubePublishJob extends Model
{
    protected $fillable = [
        'uuid',
        'user_id',
        'youtube_channel_id',
        'source_type',
        'source_id',
        'video_asset_id',
        'thumbnail_asset_id',
        'playlist_title',
        'title',
        'description',
        'tags',
        'category_id',
        'default_language',
        'privacy_status',
        'publish_at',
        'upload_trigger_at',
        'status',
        'progress',
        'youtube_video_id',
        'youtube_url',
        'effective_privacy',
        'error_message',
        'retry_count',
        'started_at',
        'uploaded_at',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $job): void {
            if (empty($job->uuid)) {
                $job->uuid = (string) Str::uuid();
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tags' => 'array',
            'publish_at' => 'datetime',
            'upload_trigger_at' => 'datetime',
            'progress' => 'integer',
            'retry_count' => 'integer',
            'started_at' => 'datetime',
            'uploaded_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<YoutubeChannel, $this>
     */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(YoutubeChannel::class, 'youtube_channel_id');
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
    public function thumbnailAsset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'thumbnail_asset_id');
    }
}
