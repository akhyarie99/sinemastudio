<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\UserRole;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string|null $uuid
 * @property string|null $google_id
 * @property string $name
 * @property string $email
 * @property string|null $phone_wa
 * @property string|null $avatar_url
 * @property UserRole $role
 * @property int $credit_balance
 * @property bool $is_banned
 * @property string|null $banned_reason
 * @property string $locale
 * @property \Illuminate\Support\Carbon|null $last_login_at
 * @property string|null $last_seen_ip
 * @property int $storage_used_bytes
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory;
    use Notifiable;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'uuid',
        'google_id',
        'name',
        'email',
        'phone_wa',
        'avatar_url',
        'role',
        'credit_balance',
        'is_banned',
        'banned_reason',
        'locale',
        'last_login_at',
        'last_seen_ip',
        'storage_used_bytes',
        'email_verified_at',
        'password',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected static function booted(): void
    {
        static::creating(function (User $user): void {
            if (empty($user->uuid)) {
                $user->uuid = (string) Str::uuid();
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
            'credit_balance' => 'integer',
            'is_banned' => 'boolean',
            'last_login_at' => 'datetime',
            'storage_used_bytes' => 'integer',
        ];
    }

    public function isAdmin(): bool
    {
        return $this->role === UserRole::Admin;
    }

    /**
     * @return HasMany<UserApiKey, $this>
     */
    public function apiKeys(): HasMany
    {
        return $this->hasMany(UserApiKey::class);
    }

    /**
     * @return HasOne<UserPreference, $this>
     */
    public function preferences(): HasOne
    {
        return $this->hasOne(UserPreference::class);
    }

    /**
     * @return HasMany<CreditLedger, $this>
     */
    public function creditLedger(): HasMany
    {
        return $this->hasMany(CreditLedger::class);
    }

    /**
     * @return HasMany<Project, $this>
     */
    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    /**
     * @return HasMany<Asset, $this>
     */
    public function assets(): HasMany
    {
        return $this->hasMany(Asset::class);
    }

    /**
     * @return HasMany<RenderUsage, $this>
     */
    public function renderUsages(): HasMany
    {
        return $this->hasMany(RenderUsage::class);
    }

    /**
     * @return HasOne<UserDriveConnection, $this>
     */
    public function driveConnection(): HasOne
    {
        return $this->hasOne(UserDriveConnection::class);
    }

    /**
     * @return HasOne<UserYoutubeOauthConfig, $this>
     */
    public function youtubeOauthConfig(): HasOne
    {
        return $this->hasOne(UserYoutubeOauthConfig::class);
    }

    /**
     * @return HasMany<YoutubeChannel, $this>
     */
    public function youtubeChannels(): HasMany
    {
        return $this->hasMany(YoutubeChannel::class)->latest('id');
    }

    /**
     * @return HasMany<YoutubePublishJob, $this>
     */
    public function youtubePublishJobs(): HasMany
    {
        return $this->hasMany(YoutubePublishJob::class)->latest('id');
    }

    /**
     * @return HasMany<MusicAlbum, $this>
     */
    public function musicAlbums(): HasMany
    {
        return $this->hasMany(MusicAlbum::class);
    }

    /**
     * @return HasMany<MusicGeneration, $this>
     */
    public function musicGenerations(): HasMany
    {
        return $this->hasMany(MusicGeneration::class);
    }
}
