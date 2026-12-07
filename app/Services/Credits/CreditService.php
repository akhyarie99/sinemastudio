<?php

declare(strict_types=1);

namespace App\Services\Credits;

use App\Enums\CreditReason;
use App\Exceptions\InsufficientCreditsException;
use App\Models\CreditLedger;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class CreditService
{
    public function grantSignupBonus(User $user): CreditLedger
    {
        $amount = (int) config('studio.credits.signup', 4);

        return $this->applyMutation(
            user: $user,
            delta: $amount,
            reason: CreditReason::Signup,
            idempotencyKey: "signup:{$user->id}",
            note: 'Bonus kredit pendaftaran akun baru',
        );
    }

    public function charge(
        User $user,
        int $amount,
        CreditReason $reason,
        ?string $idempotencyKey = null,
        ?string $refType = null,
        ?int $refId = null,
        ?string $note = null,
    ): CreditLedger {
        if ($amount <= 0) {
            throw new InvalidArgumentException('Jumlah pemotongan kredit harus lebih besar dari nol.');
        }

        return $this->applyMutation(
            user: $user,
            delta: -$amount,
            reason: $reason,
            idempotencyKey: $idempotencyKey,
            refType: $refType,
            refId: $refId,
            note: $note,
        );
    }

    public function refund(
        User $user,
        int $amount,
        ?string $idempotencyKey = null,
        ?string $refType = null,
        ?int $refId = null,
        ?string $note = null,
    ): CreditLedger {
        if ($amount <= 0) {
            throw new InvalidArgumentException('Jumlah pengembalian kredit harus lebih besar dari nol.');
        }

        return $this->applyMutation(
            user: $user,
            delta: $amount,
            reason: CreditReason::Refund,
            idempotencyKey: $idempotencyKey,
            refType: $refType,
            refId: $refId,
            note: $note ?? 'Pengembalian kredit otomatis',
        );
    }

    public function adjust(
        User $user,
        int $delta,
        CreditReason $reason = CreditReason::AdminAdjust,
        ?User $actor = null,
        ?string $idempotencyKey = null,
        ?string $refType = null,
        ?int $refId = null,
        ?string $note = null,
    ): CreditLedger {
        if ($delta === 0) {
            throw new InvalidArgumentException('Perubahan saldo kredit tidak boleh bernilai nol.');
        }

        return $this->applyMutation(
            user: $user,
            delta: $delta,
            reason: $reason,
            idempotencyKey: $idempotencyKey,
            refType: $refType,
            refId: $refId,
            note: $note,
            actor: $actor,
        );
    }

    /**
     * Verify that every user's cached credit_balance matches SUM(credit_ledger.delta).
     *
     * @return array{checked: int, mismatches: list<array{user_id: int, cached: int, ledger_sum: int}>}
     */
    public function reconcile(): array
    {
        $rows = DB::table('users')
            ->leftJoin('credit_ledger', 'users.id', '=', 'credit_ledger.user_id')
            ->groupBy('users.id', 'users.credit_balance')
            ->select([
                'users.id as user_id',
                'users.credit_balance as cached',
                DB::raw('COALESCE(SUM(credit_ledger.delta), 0) as ledger_sum'),
            ])
            ->get();

        $mismatches = [];

        foreach ($rows as $row) {
            $cached = (int) $row->cached;
            $ledgerSum = (int) $row->ledger_sum;

            if ($cached !== $ledgerSum) {
                $mismatches[] = [
                    'user_id' => (int) $row->user_id,
                    'cached' => $cached,
                    'ledger_sum' => $ledgerSum,
                ];
            }
        }

        return [
            'checked' => $rows->count(),
            'mismatches' => $mismatches,
        ];
    }

    private function applyMutation(
        User $user,
        int $delta,
        CreditReason $reason,
        ?string $idempotencyKey = null,
        ?string $refType = null,
        ?int $refId = null,
        ?string $note = null,
        ?User $actor = null,
    ): CreditLedger {
        $maxAttempts = 8;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                return DB::transaction(function () use ($user, $delta, $reason, $idempotencyKey, $refType, $refId, $note, $actor): CreditLedger {
                    if ($idempotencyKey !== null) {
                        $existing = CreditLedger::query()
                            ->where('idempotency_key', $idempotencyKey)
                            ->first();

                        if ($existing !== null) {
                            return $existing;
                        }
                    }

                    /** @var User $lockedUser */
                    $lockedUser = User::query()
                        ->whereKey($user->id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    $newBalance = $lockedUser->credit_balance + $delta;

                    if ($newBalance < 0) {
                        throw new InsufficientCreditsException(
                            required: abs($delta),
                            available: $lockedUser->credit_balance,
                        );
                    }

                    $entry = CreditLedger::query()->create([
                        'user_id' => $lockedUser->id,
                        'delta' => $delta,
                        'balance_after' => $newBalance,
                        'reason' => $reason,
                        'ref_type' => $refType,
                        'ref_id' => $refId,
                        'idempotency_key' => $idempotencyKey,
                        'note' => $note,
                        'created_by' => $actor?->id,
                    ]);

                    $lockedUser->credit_balance = $newBalance;
                    $lockedUser->save();
                    $user->credit_balance = $newBalance;

                    return $entry;
                }, 5);
            } catch (UniqueConstraintViolationException $e) {
                if ($idempotencyKey !== null) {
                    $existing = CreditLedger::query()
                        ->where('idempotency_key', $idempotencyKey)
                        ->first();

                    if ($existing !== null) {
                        return $existing;
                    }
                }

                throw $e;
            } catch (QueryException $e) {
                $isLockError = str_contains(strtolower($e->getMessage()), 'database is locked')
                    || str_contains(strtolower($e->getMessage()), 'deadlock');

                if (! $isLockError || $attempt === $maxAttempts) {
                    throw $e;
                }

                usleep($attempt * 15_000);
            }
        }

        throw new \RuntimeException('Gagal memproses mutasi kredit.');
    }
}
