<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ApiKeyProvider;
use App\Enums\ApiKeyStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;

/**
 * @property int $id
 * @property int $user_id
 * @property ApiKeyProvider $provider
 * @property int $slot
 * @property string|null $label
 * @property string $secret_encrypted
 * @property string $secret_hint
 * @property ApiKeyStatus $status
 * @property \Illuminate\Support\Carbon|null $cooldown_until
 * @property int $fail_count
 * @property \Illuminate\Support\Carbon|null $last_used_at
 * @property string|null $last_error
 */
class UserApiKey extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'provider',
        'slot',
        'label',
        'secret_encrypted',
        'secret_hint',
        'status',
        'cooldown_until',
        'fail_count',
        'last_used_at',
        'last_error',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'secret_encrypted',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'provider' => ApiKeyProvider::class,
            'slot' => 'integer',
            'status' => ApiKeyStatus::class,
            'cooldown_until' => 'datetime',
            'fail_count' => 'integer',
            'last_used_at' => 'datetime',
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
     * Decrypt the stored secret payload.
     *
     * @return array<string, string>
     */
    public function decryptedSecret(): array
    {
        /** @var array<string, string>|null $decoded */
        $decoded = json_decode(Crypt::decryptString($this->secret_encrypted), true);

        return is_array($decoded) ? $decoded : [];
    }
}
