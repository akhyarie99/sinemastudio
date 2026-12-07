<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $user_id
 * @property int $project_id
 * @property string $rendered_on
 * @property bool $was_free
 * @property int|null $credit_ledger_id
 * @property string $output_aspect
 * @property int $duration_ms
 */
class RenderUsage extends Model
{
    protected $table = 'render_usage';

    public $timestamps = false;

    protected $fillable = [
        'user_id',
        'project_id',
        'rendered_on',
        'was_free',
        'credit_ledger_id',
        'output_aspect',
        'duration_ms',
        'created_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'was_free' => 'boolean',
            'duration_ms' => 'integer',
            'created_at' => 'datetime',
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
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
