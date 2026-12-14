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
 * @property int|null $project_id
 * @property int|null $album_track_id
 * @property string $mode
 * @property string|null $title
 * @property string|null $prompt
 * @property string|null $lyrics
 * @property string|null $styles
 * @property bool $is_instrumental
 * @property string $source
 * @property string $status
 * @property int $progress
 * @property string|null $mugen_task_id
 * @property int $credit_cost
 * @property string|null $credit_ref
 * @property \Illuminate\Support\Carbon|null $refunded_at
 * @property \Illuminate\Support\Carbon|null $submitted_at
 * @property \Illuminate\Support\Carbon|null $completed_at
 * @property string|null $error_message
 * @property int $attempts
 * @property array<int, array<string, mixed>>|null $moderation_flags
 */
class MusicGeneration extends Model
{
    use HasFactory;

    public const TERMINAL_STATUSES = ['completed', 'failed', 'blocked', 'cancelled'];

    public const ACTIVE_MUGEN_STATUSES = ['submitting', 'pending', 'processing', 'downloading'];

    public const IN_FLIGHT_SUBMIT_STATUSES = ['submitting', 'pending', 'processing'];

    protected $fillable = [
        'uuid',
        'user_id',
        'project_id',
        'album_track_id',
        'mode',
        'title',
        'prompt',
        'lyrics',
        'styles',
        'is_instrumental',
        'source',
        'status',
        'progress',
        'mugen_task_id',
        'credit_cost',
        'credit_ref',
        'refunded_at',
        'submitted_at',
        'completed_at',
        'error_message',
        'attempts',
        'moderation_flags',
    ];

    protected static function booted(): void
    {
        static::creating(function (MusicGeneration $gen): void {
            if (empty($gen->uuid)) {
                $gen->uuid = (string) Str::uuid();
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
            'is_instrumental' => 'boolean',
            'progress' => 'integer',
            'credit_cost' => 'integer',
            'attempts' => 'integer',
            'refunded_at' => 'datetime',
            'submitted_at' => 'datetime',
            'completed_at' => 'datetime',
            'moderation_flags' => 'array',
        ];
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, self::TERMINAL_STATUSES, true);
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE_MUGEN_STATUSES, true);
    }

    public function canRefund(): bool
    {
        return $this->credit_cost > 0 && $this->refunded_at === null && $this->status !== 'completed';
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
     * @return BelongsTo<MusicAlbumTrack, $this>
     */
    public function albumTrack(): BelongsTo
    {
        return $this->belongsTo(MusicAlbumTrack::class, 'album_track_id');
    }

    /**
     * @return HasMany<MusicFile, $this>
     */
    public function files(): HasMany
    {
        return $this->hasMany(MusicFile::class, 'music_generation_id')->orderBy('variant');
    }
}
