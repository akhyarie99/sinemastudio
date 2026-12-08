<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AssetKind;
use App\Enums\AssetSource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $uuid
 * @property int $user_id
 * @property int|null $project_id
 * @property AssetKind $kind
 * @property string $disk
 * @property string $path
 * @property string $mime
 * @property int $size_bytes
 * @property int|null $width
 * @property int|null $height
 * @property int|null $duration_ms
 * @property AssetSource $source
 * @property array<string, mixed>|null $meta
 * @property string|null $drive_file_id
 * @property string|null $drive_web_url
 * @property \Illuminate\Support\Carbon|null $backed_up_at
 * @property \Illuminate\Support\Carbon|null $purged_from_vps_at
 */
class Asset extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'uuid',
        'user_id',
        'project_id',
        'kind',
        'disk',
        'path',
        'mime',
        'size_bytes',
        'width',
        'height',
        'duration_ms',
        'source',
        'meta',
        'drive_file_id',
        'drive_web_url',
        'backed_up_at',
        'purged_from_vps_at',
    ];

    protected static function booted(): void
    {
        static::creating(function (Asset $asset): void {
            if (empty($asset->uuid)) {
                $asset->uuid = (string) Str::uuid();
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
            'kind' => AssetKind::class,
            'source' => AssetSource::class,
            'size_bytes' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'duration_ms' => 'integer',
            'meta' => 'array',
            'backed_up_at' => 'datetime',
            'purged_from_vps_at' => 'datetime',
        ];
    }

    public function isArchivedToDrive(): bool
    {
        return $this->purged_from_vps_at !== null && ! empty($this->drive_file_id);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
