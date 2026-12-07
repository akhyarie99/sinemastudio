<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $user_id
 * @property int $dismissed_announcement_version
 * @property bool $hide_quickguide
 * @property string|null $default_voice_slug
 * @property string|null $default_visual_style_slug
 * @property int $default_gap_seconds
 * @property string $default_aspect
 */
class UserPreference extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'dismissed_announcement_version',
        'hide_quickguide',
        'default_voice_slug',
        'default_visual_style_slug',
        'default_gap_seconds',
        'default_aspect',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'dismissed_announcement_version' => 'integer',
            'hide_quickguide' => 'boolean',
            'default_gap_seconds' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
