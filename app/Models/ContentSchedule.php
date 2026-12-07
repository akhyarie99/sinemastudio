<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ScheduleStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $uuid
 * @property int $user_id
 * @property string $title
 * @property ScheduleStatus $status
 * @property int $window_days
 * @property bool $auto_render
 * @property bool $use_credit_if_quota_empty
 * @property string $aspect_ratio
 * @property string $language_code
 * @property string $timezone
 * @property \Illuminate\Support\Carbon|null $last_dispatched_at
 */
class ContentSchedule extends Model
{
    protected $fillable = [
        'uuid',
        'user_id',
        'title',
        'status',
        'window_days',
        'auto_render',
        'use_credit_if_quota_empty',
        'aspect_ratio',
        'language_code',
        'timezone',
        'last_dispatched_at',
    ];

    protected static function booted(): void
    {
        static::creating(function (ContentSchedule $schedule): void {
            if (empty($schedule->uuid)) {
                $schedule->uuid = (string) Str::uuid();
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
            'status' => ScheduleStatus::class,
            'window_days' => 'integer',
            'auto_render' => 'boolean',
            'use_credit_if_quota_empty' => 'boolean',
            'last_dispatched_at' => 'datetime',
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
     * @return HasMany<ContentScheduleItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(ContentScheduleItem::class, 'schedule_id')->orderBy('position');
    }
}
