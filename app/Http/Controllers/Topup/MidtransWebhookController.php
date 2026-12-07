<?php

declare(strict_types=1);

namespace App\Http\Controllers\Topup;

use App\Http\Controllers\Controller;
use App\Services\Credits\TopupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MidtransWebhookController extends Controller
{
    public function __construct(
        private readonly TopupService $topupService,
    ) {
    }

    public function handle(Request $request): JsonResponse
    {
        /** @var array<string, mixed> $payload */
        $payload = $request->all();
        $order = $this->topupService->handleMidtransWebhook($payload);

        return response()->json([
            'status' => 'ok',
            'order_status' => $order->status,
        ]);
    }
}
