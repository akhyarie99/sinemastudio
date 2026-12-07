<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\GenerationJobStatus;
use App\Enums\GenerationJobType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $uuid
 * @property int|null $batch_id
 * @property int $project_id
 * @property int $user_id
 * @property GenerationJobType $type
 * @property string|null $target_type
 * @property int|null $target_id
 * @property string $provider
 * @property string $model_slug
 * @property array<string, mixed> $payload
 * @property array<string, mixed>|null $result
 * @property GenerationJobStatus $status
 * @property int $attempts
 * @property string $idempotency_key
 * @property int $credit_cost
 * @property int|null $credit_ledger_id
 * @property string|null $error_code
 * @property string|null $error_message
 * @property int|null $api_key_id
 * @property \Illuminate\Support\Carbon|null $started_at
 * @property \Illuminate\Support\Carbon|null $finished_at
 */
class GenerationJob extends Model
{
    protected $fillable = [
        'uuid',
        'batch_id',
        'project_id',
        'user_id',
        'type',
        'target_type',
        'target_id',
        'provider',
        'model_slug',
        'payload',
        'result',
        'status',
        'attempts',
        'idempotency_key',
        'credit_cost',
        'credit_ledger_id',
        'error_code',
        'error_message',
        'api_key_id',
        'started_at',
        'finished_at',
    ];

    protected static function booted(): void
    {
        static::creating(function (GenerationJob $job): void {
            if (empty($job->uuid)) {
                $job->uuid = (string) Str::uuid();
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
            'type' => GenerationJobType::class,
            'status' => GenerationJobStatus::class,
            'payload' => 'array',
            'result' => 'array',
            'attempts' => 'integer',
            'credit_cost' => 'integer',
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
     * @return BelongsTo<UserApiKey, $this>
     */
    public function apiKey(): BelongsTo
    {
        return $this->belongsTo(UserApiKey::class, 'api_key_id');
    }
}
