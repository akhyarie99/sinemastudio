<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $uuid
 * @property int $user_id
 * @property int|null $package_id
 * @property int $credits
 * @property int $amount_idr
 * @property string $status
 * @property string $gateway
 * @property string|null $gateway_ref
 * @property string|null $payment_method
 * @property string|null $payment_url
 * @property string|null $note
 * @property int|null $created_by
 * @property \Illuminate\Support\Carbon|null $paid_at
 * @property \Illuminate\Support\Carbon $expires_at
 * @property array<string, mixed>|null $raw_payload
 */
class TopupOrder extends Model
{
    protected $fillable = [
        'uuid',
        'user_id',
        'package_id',
        'credits',
        'amount_idr',
        'status',
        'gateway',
        'gateway_ref',
        'payment_method',
        'payment_url',
        'note',
        'created_by',
        'paid_at',
        'expires_at',
        'raw_payload',
    ];

    protected static function booted(): void
    {
        static::creating(function (TopupOrder $order): void {
            if (empty($order->uuid)) {
                $order->uuid = (string) Str::uuid();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'credits' => 'integer',
            'amount_idr' => 'integer',
            'paid_at' => 'datetime',
            'expires_at' => 'datetime',
            'raw_payload' => 'array',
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
     * @return BelongsTo<CreditPackage, $this>
     */
    public function package(): BelongsTo
    {
        return $this->belongsTo(CreditPackage::class, 'package_id');
    }
}
