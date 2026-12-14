<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ProjectStatus;
use App\Enums\ProjectType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $uuid
 * @property int $user_id
 * @property ProjectType $type
 * @property string $title
 * @property string|null $category
 * @property int|null $niche_id
 * @property int|null $motion_style_id
 * @property string|null $topic
 * @property string $language_code
 * @property float $duration_minutes
 * @property array<string, mixed>|null $chosen_angle
 * @property list<array<string, mixed>>|null $angles
 * @property int|null $visual_style_id
 * @property int|null $voice_id
 * @property string|null $voice_style_note
 * @property string $aspect_ratio
 * @property array<string, mixed>|null $character_dna
 * @property int|null $character_ref_asset_id
 * @property array<string, mixed>|null $seo
 * @property array<string, mixed>|null $render_settings
 * @property ProjectStatus $status
 * @property int $progress_pct
 * @property int|null $thumbnail_asset_id
 */
class Project extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'uuid',
        'user_id',
        'video_series_id',
        'series_part_number',
        'type',
        'title',
        'category',
        'niche_id',
        'motion_style_id',
        'topic',
        'language_code',
        'duration_minutes',
        'chosen_angle',
        'angles',
        'visual_style_id',
        'voice_id',
        'voice_style_note',
        'aspect_ratio',
        'character_dna',
        'character_ref_asset_id',
        'seo',
        'render_settings',
        'status',
        'progress_pct',
        'thumbnail_asset_id',
    ];

    protected static function booted(): void
    {
        static::creating(function (Project $project): void {
            if (empty($project->uuid)) {
                $project->uuid = (string) Str::uuid();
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
            'type' => ProjectType::class,
            'status' => ProjectStatus::class,
            'duration_minutes' => 'float',
            'chosen_angle' => 'array',
            'angles' => 'array',
            'character_dna' => 'array',
            'seo' => 'array',
            'render_settings' => 'array',
            'progress_pct' => 'integer',
            'series_part_number' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<VideoSeries, $this>
     */
    public function series(): BelongsTo
    {
        return $this->belongsTo(VideoSeries::class, 'video_series_id');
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
     * @return BelongsTo<MotionStyle, $this>
     */
    public function motionStyle(): BelongsTo
    {
        return $this->belongsTo(MotionStyle::class);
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
     * @return HasOne<MotionPlan, $this>
     */
    public function motionPlan(): HasOne
    {
        return $this->hasOne(MotionPlan::class);
    }

    /**
     * @return HasMany<Asset, $this>
     */
    public function assets(): HasMany
    {
        return $this->hasMany(Asset::class);
    }

    /**
     * @return HasMany<GenerationJob, $this>
     */
    public function generationJobs(): HasMany
    {
        return $this->hasMany(GenerationJob::class);
    }

    /**
     * @return HasMany<Scene, $this>
     */
    public function scenes(): HasMany
    {
        return $this->hasMany(Scene::class)->orderBy('position');
    }

    /**
     * @return HasMany<GenerationBatch, $this>
     */
    public function batches(): HasMany
    {
        return $this->hasMany(GenerationBatch::class)->latest('id');
    }
}
