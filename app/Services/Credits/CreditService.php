<?php

declare(strict_types=1);

namespace App\Services\Credits;

use App\Enums\CreditReason;
use App\Models\CreditLedger;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class CreditService
{
    public function grantSignupBonus(User $user): CreditLedger
    {
        $amount = (int) config('studio.credits.signup', 4);
        $idempotencyKey = "signup:{$user->id}";

        return DB::transaction(function () use ($user, $amount, $idempotencyKey): CreditLedger {
            $existing = CreditLedger::query()
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            /** @var User $lockedUser */
            $lockedUser = User::query()
                ->whereKey($user->id)
                ->lockForUpdate()
                ->firstOrFail();

            $newBalance = $lockedUser->credit_balance + $amount;

            $entry = CreditLedger::query()->create([
                'user_id' => $lockedUser->id,
                'delta' => $amount,
                'balance_after' => $newBalance,
                'reason' => CreditReason::Signup,
                'idempotency_key' => $idempotencyKey,
                'note' => 'Bonus kredit pendaftaran akun baru',
            ]);

            $lockedUser->credit_balance = $newBalance;
            $lockedUser->save();

            return $entry;
        });
    }
}
