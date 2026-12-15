<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;

/**
 * @property int $id
 * @property int $user_id
 * @property string $client_id
 * @property string $client_secret_encrypted
 * @property string|null $label
 */
class UserYoutubeOauthConfig extends Model
{
    protected $fillable = [
        'user_id',
        'client_id',
        'client_secret_encrypted',
        'label',
    ];

    protected $hidden = [
        'client_secret_encrypted',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function decryptedClientSecret(): string
    {
        return trim(Crypt::decryptString($this->client_secret_encrypted));
    }
}
