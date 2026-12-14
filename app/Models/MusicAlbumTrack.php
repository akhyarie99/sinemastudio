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
 * @property int $music_album_id
 * @property int $position
 * @property string $title
 * @property string|null $lyrics
 * @property string|null $mugen_prompt
 * @property string|null $styles
 * @property bool $is_instrumental
 * @property array<int, array<string, mixed>>|null $video_clips
 * @property int|null $selected_music_file_id
 * @property int|null $rendered_clip_asset_id
 * @property array<string, mixed>|null $seo_package
 * @property int|null $thumbnail_asset_id
 * @property string $status
 */
class MusicAlbumTrack extends Model
{
    use HasFactory;

    protected $fillable = [
        'uuid',
        'music_album_id',
        'position',
        'title',
        'lyrics',
        'mugen_prompt',
        'styles',
        'is_instrumental',
        'video_clips',
        'selected_music_file_id',
        'rendered_clip_asset_id',
        'seo_package',
        'thumbnail_asset_id',
        'status',
    ];

    protected static function booted(): void
    {
        static::creating(function (MusicAlbumTrack $track): void {
            if (empty($track->uuid)) {
                $track->uuid = (string) Str::uuid();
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
            'position' => 'integer',
            'is_instrumental' => 'boolean',
            'video_clips' => 'array',
            'selected_music_file_id' => 'integer',
            'seo_package' => 'array',
        ];
    }

    /**
     * @return BelongsTo<MusicAlbum, $this>
     */
    public function album(): BelongsTo
    {
        return $this->belongsTo(MusicAlbum::class, 'music_album_id');
    }

    /**
     * @return BelongsTo<MusicFile, $this>
     */
    public function selectedMusicFile(): BelongsTo
    {
        return $this->belongsTo(MusicFile::class, 'selected_music_file_id');
    }

    /**
     * @return BelongsTo<Asset, $this>
     */
    public function renderedClipAsset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'rendered_clip_asset_id');
    }

    /**
     * @return BelongsTo<Asset, $this>
     */
    public function thumbnailAsset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'thumbnail_asset_id');
    }

    /**
     * @return HasMany<MusicGeneration, $this>
     */
    public function generations(): HasMany
    {
        return $this->hasMany(MusicGeneration::class, 'album_track_id')->latest();
    }
}
