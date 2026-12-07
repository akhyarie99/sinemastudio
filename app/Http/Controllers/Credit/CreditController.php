<?php

declare(strict_types=1);

namespace App\Http\Controllers\Credit;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CreditController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $ledger = $user->creditLedger()
            ->latest('id')
            ->limit(50)
            ->get([
                'id',
                'delta',
                'balance_after',
                'reason',
                'ref_type',
                'ref_id',
                'note',
                'created_at',
            ]);

        return response()->json([
            'credit_balance' => $user->credit_balance,
            'ledger' => $ledger,
        ]);
    }
}
