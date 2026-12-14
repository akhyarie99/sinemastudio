<?php

declare(strict_types=1);

namespace App\Http\Controllers\Topup;

use App\Http\Controllers\Controller;
use App\Models\CreditPackage;
use App\Models\TopupOrder;
use App\Models\User;
use App\Services\Credits\TopupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class TopupController extends Controller
{
    public function __construct(
        private readonly TopupService $topupService,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $orders = TopupOrder::query()
            ->where('user_id', $user->id)
            ->with('package:id,slug,name')
            ->latest('id')
            ->limit(30)
            ->get();

        return response()->json(['orders' => $orders]);
    }

    public function store(Request $request): JsonResponse
    {
        /** @var array{package_slug?: string|null, custom_credits?: int|null} $validated */
        $validated = $request->validate([
            'package_slug' => ['required_without:custom_credits', 'nullable', 'string', 'exists:credit_packages,slug'],
            'custom_credits' => ['required_without:package_slug', 'nullable', 'integer', 'min:5', 'max:50000'],
        ]);

        /** @var User $user */
        $user = $request->user();

        if (! empty($validated['package_slug'])) {
            $package = CreditPackage::query()
                ->where('slug', $validated['package_slug'])
                ->where('is_active', true)
                ->firstOrFail();

            $order = $this->topupService->createOrder($user, $package);
        } else {
            $order = $this->topupService->createCustomOrder($user, (int) ($validated['custom_credits'] ?? 10));
        }

        return response()->json([
            'order' => $order,
            'payment_url' => $order->payment_url,
        ], 201);
    }
}
