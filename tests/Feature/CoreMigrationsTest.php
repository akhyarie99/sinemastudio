<?php

declare(strict_types=1);

use App\Enums\CreditReason;
use App\Models\CreditLedger;
use App\Models\User;
use Illuminate\Support\Facades\Schema;

it('has all core tables and expected columns', function () {
    expect(Schema::hasColumns('users', [
        'id', 'uuid', 'google_id', 'name', 'email', 'avatar_url',
        'role', 'credit_balance', 'is_banned', 'banned_reason', 'locale',
        'last_login_at', 'last_seen_ip', 'storage_used_bytes',
    ]))->toBeTrue();

    expect(Schema::hasColumns('user_api_keys', [
        'id', 'user_id', 'provider', 'slot', 'label', 'secret_encrypted',
        'secret_hint', 'status', 'cooldown_until', 'fail_count', 'last_used_at', 'last_error',
    ]))->toBeTrue();

    expect(Schema::hasColumns('user_preferences', [
        'id', 'user_id', 'dismissed_announcement_version', 'hide_quickguide',
        'default_voice_slug', 'default_visual_style_slug', 'default_gap_seconds', 'default_aspect',
    ]))->toBeTrue();

    expect(Schema::hasColumns('credit_ledger', [
        'id', 'user_id', 'delta', 'balance_after', 'reason',
        'ref_type', 'ref_id', 'idempotency_key', 'note', 'created_by',
    ]))->toBeTrue();

    expect(Schema::hasColumns('site_settings', ['key', 'value']))->toBeTrue();
});

it('enforces append-only behavior on credit_ledger model', function () {
    $user = User::factory()->create();
    $entry = CreditLedger::create([
        'user_id' => $user->id,
        'delta' => 4,
        'balance_after' => 4,
        'reason' => CreditReason::Signup,
    ]);

    expect(fn () => $entry->update(['delta' => 99]))->toThrow(LogicException::class);
    expect(fn () => $entry->delete())->toThrow(LogicException::class);
});
