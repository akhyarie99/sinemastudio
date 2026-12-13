<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $uuid
 * @property int $music_generation_id
 * @property int|null $asset_id
 * @property int $variant
 * @property string $mugen_file_id
 * @property string|null $mugen_download_url
 * @property int|null $size_bytes
 * @property int|null $duration_seconds
 * @property \Illuminate\Support\Carbon|null $downloaded_at
 * @property \Illuminate\Support\Carbon|null $expires_at
 */
class MusicFile extends Model
{
    use HasFactory;

    protected $fillable = [
        'uuid',
        'music_generation_id',
        'asset_id',
        'variant',
        'mugen_file_id',
        'mugen_download_url',
        'size_bytes',
        'duration_seconds',
        'downloaded_at',
        'expires_at',
    ];

    protected static function booted(): void
    {
        static::creating(function (MusicFile $file): void {
            if (empty($file->uuid)) {
                $file->uuid = (string) Str::uuid();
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
            'variant' => 'integer',
            'size_bytes' => 'integer',
            'duration_seconds' => 'integer',
            'downloaded_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<MusicGeneration, $this>
     */
    public function generation(): BelongsTo
    {
        return $this->belongsTo(MusicGeneration::class, 'music_generation_id');
    }

    /**
     * @return BelongsTo<Asset, $this>
     */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }
}
