<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CreditReason;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Append-only ledger for all user credit balance mutations.
 *
 * @property int $id
 * @property int $user_id
 * @property int $delta
 * @property int $balance_after
 * @property CreditReason $reason
 * @property string|null $ref_type
 * @property int|null $ref_id
 * @property string|null $idempotency_key
 * @property string|null $note
 * @property int|null $created_by
 */
class CreditLedger extends Model
{
    protected $table = 'credit_ledger';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'delta',
        'balance_after',
        'reason',
        'ref_type',
        'ref_id',
        'idempotency_key',
        'note',
        'created_by',
    ];

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('Credit ledger rows are append-only and cannot be updated.');
        });

        static::deleting(function (): void {
            throw new LogicException('Credit ledger rows are append-only and cannot be deleted.');
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'delta' => 'integer',
            'balance_after' => 'integer',
            'reason' => CreditReason::class,
            'ref_id' => 'integer',
            'created_by' => 'integer',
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
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
