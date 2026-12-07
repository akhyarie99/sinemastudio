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
 * @property int $project_id
 * @property int $user_id
 * @property string $status
 * @property int $gap_seconds
 * @property int $total
 * @property int $done
 * @property int $failed
 * @property \Illuminate\Support\Carbon|null $started_at
 * @property \Illuminate\Support\Carbon|null $finished_at
 */
class GenerationBatch extends Model
{
    protected $fillable = [
        'uuid',
        'project_id',
        'user_id',
        'status',
        'gap_seconds',
        'total',
        'done',
        'failed',
        'started_at',
        'finished_at',
    ];

    protected static function booted(): void
    {
        static::creating(function (GenerationBatch $batch): void {
            if (empty($batch->uuid)) {
                $batch->uuid = (string) Str::uuid();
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
            'gap_seconds' => 'integer',
            'total' => 'integer',
            'done' => 'integer',
            'failed' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<GenerationJob, $this>
     */
    public function jobs(): HasMany
    {
        return $this->hasMany(GenerationJob::class, 'batch_id');
    }
}
