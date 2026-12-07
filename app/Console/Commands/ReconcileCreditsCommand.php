<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Credits\CreditService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

final class ReconcileCreditsCommand extends Command
{
    protected $signature = 'credits:reconcile';

    protected $description = 'Memastikan saldo kredit seluruh pengguna sama dengan jumlah mutasi pada credit_ledger';

    public function handle(CreditService $creditService): int
    {
        $result = $creditService->reconcile();
        $checked = $result['checked'];
        $mismatches = $result['mismatches'];

        if ($mismatches === []) {
            $this->info("Rekonsiliasi kredit berhasil: {$checked} akun sesuai.");

            return self::SUCCESS;
        }

        foreach ($mismatches as $mismatch) {
            Log::error('Credit ledger mismatch detected', $mismatch);
            $this->error(sprintf(
                'Ketidakcocokan pada user_id=%d: cached=%d, ledger_sum=%d',
                $mismatch['user_id'],
                $mismatch['cached'],
                $mismatch['ledger_sum'],
            ));
        }

        return self::FAILURE;
    }
}
