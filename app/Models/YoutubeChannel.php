<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $uuid
 * @property int $user_id
 * @property string $channel_id
 * @property string $channel_title
 * @property string|null $channel_handle
 * @property string|null $thumbnail_url
 * @property string|null $google_email
 * @property string $category_tag
 * @property string $oauth_source
 * @property string|null $custom_client_id
 * @property string|null $custom_client_secret_encrypted
 * @property string $refresh_token_encrypted
 * @property string|null $access_token_encrypted
 * @property \Illuminate\Support\Carbon|null $token_expires_at
 * @property string $default_privacy
 * @property string $default_category_id
 * @property int $daily_upload_limit
 * @property int $min_gap_minutes
 * @property string|null $last_error
 * @property \Illuminate\Support\Carbon|null $last_uploaded_at
 */
class YoutubeChannel extends Model
{
    protected $fillable = [
        'uuid',
        'user_id',
        'channel_id',
        'channel_title',
        'channel_handle',
        'thumbnail_url',
        'google_email',
        'category_tag',
        'oauth_source',
        'custom_client_id',
        'custom_client_secret_encrypted',
        'refresh_token_encrypted',
        'access_token_encrypted',
        'token_expires_at',
        'default_privacy',
        'default_category_id',
        'daily_upload_limit',
        'min_gap_minutes',
        'last_error',
        'last_uploaded_at',
    ];

    protected $hidden = [
        'custom_client_secret_encrypted',
        'refresh_token_encrypted',
        'access_token_encrypted',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $channel): void {
            if (empty($channel->uuid)) {
                $channel->uuid = (string) Str::uuid();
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
            'token_expires_at' => 'datetime',
            'daily_upload_limit' => 'integer',
            'min_gap_minutes' => 'integer',
            'last_uploaded_at' => 'datetime',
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
     * @return HasMany<YoutubePublishJob, $this>
     */
    public function publishJobs(): HasMany
    {
        return $this->hasMany(YoutubePublishJob::class, 'youtube_channel_id')->latest('id');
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

    public function decryptedCustomClientSecret(): ?string
    {
        if (empty($this->custom_client_secret_encrypted)) {
            return null;
        }

        return trim(Crypt::decryptString($this->custom_client_secret_encrypted));
    }
}
