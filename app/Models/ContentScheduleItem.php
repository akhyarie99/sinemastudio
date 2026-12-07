<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ProjectType;
use App\Enums\ScheduleItemStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $uuid
 * @property int $schedule_id
 * @property int $user_id
 * @property int $position
 * @property \Illuminate\Support\Carbon $scheduled_for
 * @property ProjectType $project_type
 * @property string $topic
 * @property string|null $tone
 * @property float $duration_minutes
 * @property string $aspect_ratio
 * @property string $language_code
 * @property int|null $niche_id
 * @property int|null $visual_style_id
 * @property int|null $motion_style_id
 * @property int|null $voice_id
 * @property bool $auto_render
 * @property bool $use_credit_if_quota_empty
 * @property int|null $project_id
 * @property int|null $output_asset_id
 * @property ScheduleItemStatus $status
 * @property string|null $current_step
 * @property array<string, mixed>|null $qa_report
 * @property int $retry_count
 * @property string|null $error_message
 * @property \Illuminate\Support\Carbon|null $notified_at
 * @property \Illuminate\Support\Carbon|null $completed_at
 */
class ContentScheduleItem extends Model
{
    protected $fillable = [
        'uuid',
        'schedule_id',
        'user_id',
        'position',
        'scheduled_for',
        'project_type',
        'topic',
        'tone',
        'duration_minutes',
        'aspect_ratio',
        'language_code',
        'niche_id',
        'visual_style_id',
        'motion_style_id',
        'voice_id',
        'auto_render',
        'use_credit_if_quota_empty',
        'project_id',
        'output_asset_id',
        'status',
        'current_step',
        'qa_report',
        'retry_count',
        'error_message',
        'notified_at',
        'completed_at',
    ];

    protected static function booted(): void
    {
        static::creating(function (ContentScheduleItem $item): void {
            if (empty($item->uuid)) {
                $item->uuid = (string) Str::uuid();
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
            'scheduled_for' => 'datetime',
            'project_type' => ProjectType::class,
            'duration_minutes' => 'float',
            'niche_id' => 'integer',
            'visual_style_id' => 'integer',
            'motion_style_id' => 'integer',
            'voice_id' => 'integer',
            'auto_render' => 'boolean',
            'use_credit_if_quota_empty' => 'boolean',
            'status' => ScheduleItemStatus::class,
            'qa_report' => 'array',
            'retry_count' => 'integer',
            'notified_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<ContentSchedule, $this>
     */
    public function schedule(): BelongsTo
    {
        return $this->belongsTo(ContentSchedule::class, 'schedule_id');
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

    /**
     * @return BelongsTo<Asset, $this>
     */
    public function outputAsset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'output_asset_id');
    }
}
