<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $uuid
 * @property int $user_id
 * @property string $title
 * @property string $theme_idea
 * @property string $genre
 * @property string $language_code
 * @property string $aspect_ratio
 * @property int $track_count
 * @property int $shots_per_track
 * @property string|null $visual_style_id
 * @property array<string, mixed>|null $character_dna
 * @property string|null $character_lock_summary
 * @property array<int, array<string, mixed>>|null $tracks_outline
 * @property int|null $compiled_asset_id
 * @property array<int, array<string, mixed>>|null $compiled_chapters
 * @property array<string, mixed>|null $seo_package
 * @property int|null $thumbnail_asset_id
 * @property int|null $youtube_channel_id
 * @property string $status
 * @property string|null $error_message
 */
class MusicAlbum extends Model
{
    use HasFactory;

    protected $fillable = [
        'uuid',
        'user_id',
        'title',
        'theme_idea',
        'genre',
        'language_code',
        'aspect_ratio',
        'track_count',
        'shots_per_track',
        'visual_style_id',
        'character_dna',
        'character_lock_summary',
        'tracks_outline',
        'compiled_asset_id',
        'compiled_chapters',
        'seo_package',
        'thumbnail_asset_id',
        'youtube_channel_id',
        'status',
        'error_message',
    ];

    protected static function booted(): void
    {
        static::creating(function (MusicAlbum $album): void {
            if (empty($album->uuid)) {
                $album->uuid = (string) Str::uuid();
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    protected function casts(): array
    {
        return [
            'track_count' => 'integer',
            'shots_per_track' => 'integer',
            'character_dna' => 'array',
            'tracks_outline' => 'array',
            'compiled_chapters' => 'array',
            'seo_package' => 'array',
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
    public function youtubeChannel(): BelongsTo
    {
        return $this->belongsTo(YoutubeChannel::class, 'youtube_channel_id');
    }

    /**
     * @return BelongsTo<Asset, $this>
     */
    public function compiledAsset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'compiled_asset_id');
    }

    /**
     * @return BelongsTo<Asset, $this>
     */
    public function thumbnailAsset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'thumbnail_asset_id');
    }

    /**
     * @return HasMany<MusicAlbumTrack, $this>
     */
    public function tracks(): HasMany
    {
        return $this->hasMany(MusicAlbumTrack::class)->orderBy('position');
    }
}
