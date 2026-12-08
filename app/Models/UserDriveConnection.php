<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;

/**
 * @property int $id
 * @property int $user_id
 * @property string|null $drive_email
 * @property string|null $folder_id
 * @property string $refresh_token_encrypted
 * @property string|null $access_token_encrypted
 * @property \Illuminate\Support\Carbon|null $token_expires_at
 * @property bool $auto_backup
 * @property int $retention_days
 * @property \Illuminate\Support\Carbon|null $last_synced_at
 * @property string|null $last_error
 */
class UserDriveConnection extends Model
{
    protected $fillable = [
        'user_id',
        'drive_email',
        'folder_id',
        'refresh_token_encrypted',
        'access_token_encrypted',
        'token_expires_at',
        'auto_backup',
        'retention_days',
        'last_synced_at',
        'last_error',
    ];

    protected $hidden = [
        'refresh_token_encrypted',
        'access_token_encrypted',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'token_expires_at' => 'datetime',
            'auto_backup' => 'boolean',
            'retention_days' => 'integer',
            'last_synced_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function decryptedRefreshToken(): string
    {
        return trim(Crypt::decryptString($this->refresh_token_encrypted));
    }

    public function decryptedAccessToken(): ?string
    {
        if (empty($this->access_token_encrypted)) {
            return null;
        }

        return trim(Crypt::decryptString($this->access_token_encrypted));
    }
}
