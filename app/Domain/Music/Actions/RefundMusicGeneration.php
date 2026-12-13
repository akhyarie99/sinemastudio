<?php

declare(strict_types=1);

namespace App\Domain\Music\Actions;

use App\Models\MusicGeneration;
use App\Services\Credits\CreditService;
use Illuminate\Support\Facades\DB;

final class RefundMusicGeneration
{
    public function __construct(
        private readonly CreditService $creditService,
    ) {
    }

    public function handle(MusicGeneration $generation, ?string $reason = null): bool
    {
        return DB::transaction(function () use ($generation, $reason): bool {
            /** @var MusicGeneration|null $locked */
            $locked = MusicGeneration::query()->whereKey($generation->id)->lockForUpdate()->first();
            if ($locked === null) {
                return false;
            }

            if ($locked->credit_cost <= 0 || $locked->refunded_at !== null) {
                return false;
            }

            $user = $locked->user;
            if ($user === null) {
                return false;
            }

            $this->creditService->refund(
                user: $user,
                amount: $locked->credit_cost,
                idempotencyKey: "music:refund:{$locked->uuid}",
                refType: 'music_gen',
                refId: $locked->id,
                note: $reason ? "Refund Musik AI: {$reason}" : "Refund otomatis Musik AI ({$locked->title})",
            );

            $locked->forceFill([
                'refunded_at' => now(),
            ])->save();

            return true;
        });
    }
}
