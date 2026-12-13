<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $uuid
 * @property int $user_id
 * @property int|null $niche_id
 * @property int|null $visual_style_id
 * @property int|null $voice_id
 * @property string $title
 * @property string $topic
 * @property list<array<string, mixed>>|null $source_angles
 * @property string $language_code
 * @property string $aspect_ratio
 * @property int $episode_count
 * @property float $duration_per_episode
 * @property array<string, mixed>|null $character_dna
 * @property int|null $character_ref_asset_id
 * @property list<array<string, mixed>>|null $outline
 * @property string $status
 */
class VideoSeries extends Model
{
    protected $fillable = [
        'uuid',
        'user_id',
        'niche_id',
        'visual_style_id',
        'voice_id',
        'title',
        'topic',
        'source_angles',
        'language_code',
        'aspect_ratio',
        'episode_count',
        'duration_per_episode',
        'character_dna',
        'character_ref_asset_id',
        'outline',
        'status',
    ];

    protected static function booted(): void
    {
        static::creating(function (VideoSeries $series): void {
            if (empty($series->uuid)) {
                $series->uuid = (string) Str::uuid();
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
            'source_angles' => 'array',
            'character_dna' => 'array',
            'outline' => 'array',
            'episode_count' => 'integer',
            'duration_per_episode' => 'float',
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
     * @return BelongsTo<Niche, $this>
     */
    public function niche(): BelongsTo
    {
        return $this->belongsTo(Niche::class);
    }

    /**
     * @return BelongsTo<VisualStyle, $this>
     */
    public function visualStyle(): BelongsTo
    {
        return $this->belongsTo(VisualStyle::class);
    }

    /**
     * @return BelongsTo<Voice, $this>
     */
    public function voice(): BelongsTo
    {
        return $this->belongsTo(Voice::class);
    }

    /**
     * @return HasMany<Project, $this>
     */
    public function projects(): HasMany
    {
        return $this->hasMany(Project::class, 'video_series_id')->orderBy('series_part_number');
    }
}
