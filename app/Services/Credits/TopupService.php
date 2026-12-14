<?php

declare(strict_types=1);

namespace App\Services\Credits;

use App\Enums\CreditReason;
use App\Models\CreditPackage;
use App\Models\SiteSetting;
use App\Models\TopupOrder;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class TopupService
{
    public const DEFAULT_CUSTOM_RATE_IDR = 176;

    public function __construct(
        private readonly CreditService $creditService,
    ) {
    }

    public function customRatePerCreditIdr(): int
    {
        $val = SiteSetting::getValue('custom_topup_rate_idr', ['rate_idr' => self::DEFAULT_CUSTOM_RATE_IDR]);
        $rate = is_array($val) ? (int) ($val['rate_idr'] ?? self::DEFAULT_CUSTOM_RATE_IDR) : self::DEFAULT_CUSTOM_RATE_IDR;

        return max(10, $rate);
    }

    public function createOrder(User $user, CreditPackage $package): TopupOrder
    {
        $uuid = (string) Str::uuid();
        $gatewayRef = 'SINEMA-'.strtoupper(substr(str_replace('-', '', $uuid), 0, 16));

        $order = TopupOrder::query()->create([
            'uuid' => $uuid,
            'user_id' => $user->id,
            'package_id' => $package->id,
            'credits' => $package->credits,
            'amount_idr' => $package->price_idr,
            'status' => 'pending',
            'gateway' => 'midtrans',
            'gateway_ref' => $gatewayRef,
            'expires_at' => now()->addHours(24),
        ]);

        $paymentUrl = $this->createMidtransSnapUrl($order, $user, $package);
        $order->forceFill(['payment_url' => $paymentUrl])->save();

        return $order;
    }

    public function createCustomOrder(User $user, int $credits): TopupOrder
    {
        $safeCredits = max(5, min(50000, $credits));
        $rate = $this->customRatePerCreditIdr();
        $amountIdr = max(1000, $safeCredits * $rate);

        $uuid = (string) Str::uuid();
        $gatewayRef = 'SINEMA-'.strtoupper(substr(str_replace('-', '', $uuid), 0, 16));

        $order = TopupOrder::query()->create([
            'uuid' => $uuid,
            'user_id' => $user->id,
            'package_id' => null,
            'credits' => $safeCredits,
            'amount_idr' => $amountIdr,
            'status' => 'pending',
            'gateway' => 'midtrans',
            'gateway_ref' => $gatewayRef,
            'note' => "Top-up kustom {$safeCredits} kredit",
            'expires_at' => now()->addHours(24),
        ]);

        $paymentUrl = $this->createMidtransSnapUrl($order, $user, null);
        $order->forceFill(['payment_url' => $paymentUrl])->save();

        return $order;
    }

    public function createManualAdminOrder(
        User $user,
        User $admin,
        int $credits,
        int $amountIdr,
        bool $markPaidNow = true,
        ?string $note = null,
    ): TopupOrder {
        $uuid = (string) Str::uuid();
        $gatewayRef = 'SINEMA-'.strtoupper(substr(str_replace('-', '', $uuid), 0, 16));
        $cleanNote = trim((string) $note) ?: ($markPaidNow ? 'Top-up manual oleh admin' : 'Order tester Midtrans oleh admin');

        if (! $markPaidNow) {
            if ($amountIdr < 1000) {
                throw new HttpException(422, 'Nominal Midtrans minimal Rp 1.000.');
            }

            $order = TopupOrder::query()->create([
                'uuid' => $uuid,
                'user_id' => $user->id,
                'package_id' => null,
                'credits' => $credits,
                'amount_idr' => $amountIdr,
                'status' => 'pending',
                'gateway' => 'midtrans',
                'gateway_ref' => $gatewayRef,
                'note' => $cleanNote,
                'created_by' => $admin->id,
                'expires_at' => now()->addHours(24),
            ]);

            $paymentUrl = $this->createMidtransSnapUrl($order, $user, null);
            $order->forceFill(['payment_url' => $paymentUrl])->save();

            return $order->fresh(['user:id,name,email,credit_balance']);
        }

        return DB::transaction(function () use ($uuid, $gatewayRef, $user, $admin, $credits, $amountIdr, $cleanNote): TopupOrder {
            $order = TopupOrder::query()->create([
                'uuid' => $uuid,
                'user_id' => $user->id,
                'package_id' => null,
                'credits' => $credits,
                'amount_idr' => max(0, $amountIdr),
                'status' => 'paid',
                'gateway' => 'manual',
                'gateway_ref' => $gatewayRef,
                'payment_method' => 'manual_admin',
                'note' => $cleanNote,
                'created_by' => $admin->id,
                'paid_at' => now(),
                'expires_at' => now()->addHours(24),
            ]);

            $this->creditService->adjust(
                user: $user,
                delta: $credits,
                reason: CreditReason::Topup,
                actor: $admin,
                idempotencyKey: "topup:{$order->uuid}",
                refType: 'topup_order',
                refId: $order->id,
                note: "Top up manual {$credits} kredit ({$cleanNote})",
            );

            return $order->fresh(['user:id,name,email,credit_balance']);
        });
    }

    public function approveManualOrder(TopupOrder $order, User $admin, ?string $paymentMethod = null, ?string $note = null): TopupOrder
    {
        return DB::transaction(function () use ($order, $admin, $paymentMethod, $note): TopupOrder {
            /** @var TopupOrder $locked */
            $locked = TopupOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'paid') {
                return $locked->fresh(['user:id,name,email,credit_balance']);
            }

            $user = $locked->user()->firstOrFail();
            $extraNote = trim((string) $note);
            $this->creditService->adjust(
                user: $user,
                delta: $locked->credits,
                reason: CreditReason::Topup,
                actor: $admin,
                idempotencyKey: "topup:{$locked->uuid}",
                refType: 'topup_order',
                refId: $locked->id,
                note: $extraNote !== ''
                    ? "Top up manual lunas {$locked->credits} kredit ({$extraNote})"
                    : "Top up manual lunas {$locked->credits} kredit ({$locked->gateway_ref})",
            );

            $locked->forceFill([
                'status' => 'paid',
                'payment_method' => $paymentMethod ?: 'manual_admin',
                'note' => $extraNote !== '' ? $extraNote : $locked->note,
                'created_by' => $locked->created_by ?? $admin->id,
                'paid_at' => now(),
            ])->save();

            return $locked->fresh(['user:id,name,email,credit_balance']);
        });
    }

    /**
     * Handle Midtrans webhook with strict SHA512 signature verification and idempotency.
     *
     * @param  array<string, mixed>  $payload
     */
    public function handleMidtransWebhook(array $payload): TopupOrder
    {
        $orderId = (string) ($payload['order_id'] ?? '');
        $statusCode = (string) ($payload['status_code'] ?? '');
        $grossAmount = (string) ($payload['gross_amount'] ?? '');
        $signatureKey = (string) ($payload['signature_key'] ?? '');
        $serverKey = (string) config('services.midtrans.server_key', '');

        $expected = hash('sha512', $orderId.$statusCode.$grossAmount.$serverKey);
        if ($orderId === '' || $signatureKey === '' || ! hash_equals($expected, $signatureKey)) {
            throw new HttpException(403, 'Signature webhook Midtrans tidak valid.');
        }

        return DB::transaction(function () use ($orderId, $payload): TopupOrder {
            /** @var TopupOrder $order */
            $order = TopupOrder::query()
                ->where('gateway', 'midtrans')
                ->where('gateway_ref', $orderId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($order->status === 'paid') {
                // Idempotent webhook handling: duplicate webhook must not double-credit.
                return $order;
            }

            $txStatus = strtolower((string) ($payload['transaction_status'] ?? ''));
            $fraudStatus = strtolower((string) ($payload['fraud_status'] ?? 'accept'));
            $paymentType = isset($payload['payment_type']) ? (string) $payload['payment_type'] : null;

            $isSettled = $txStatus === 'settlement' || ($txStatus === 'capture' && $fraudStatus === 'accept');

            if ($isSettled) {
                $user = $order->user()->firstOrFail();
                $this->creditService->adjust(
                    user: $user,
                    delta: $order->credits,
                    reason: CreditReason::Topup,
                    idempotencyKey: "topup:{$order->uuid}",
                    refType: 'topup_order',
                    refId: $order->id,
                    note: "Top up {$order->credits} kredit ({$order->gateway_ref})",
                );

                $order->forceFill([
                    'status' => 'paid',
                    'payment_method' => $paymentType,
                    'paid_at' => now(),
                    'raw_payload' => $payload,
                ])->save();
            } elseif ($txStatus === 'expire') {
                $order->forceFill([
                    'status' => 'expired',
                    'raw_payload' => $payload,
                ])->save();
            } elseif (in_array($txStatus, ['cancel', 'deny', 'failure'], true)) {
                $order->forceFill([
                    'status' => 'failed',
                    'raw_payload' => $payload,
                ])->save();
            } else {
                $order->forceFill([
                    'payment_method' => $paymentType ?? $order->payment_method,
                    'raw_payload' => $payload,
                ])->save();
            }

            return $order;
        });
    }

    private function createMidtransSnapUrl(TopupOrder $order, User $user, ?CreditPackage $package): string
    {
        $serverKey = (string) config('services.midtrans.server_key', '');
        if ($serverKey === '') {
            return url("/topups/mock-checkout/{$order->uuid}");
        }

        $isProd = (bool) config('services.midtrans.is_production', false);
        $snapBase = $isProd
            ? 'https://app.midtrans.com/snap/v1/transactions'
            : 'https://app.sandbox.midtrans.com/snap/v1/transactions';

        $itemId = $package !== null ? $package->slug : 'custom-credits';
        $itemName = $package !== null ? $package->name : "Top Up Kustom ({$order->credits} Kredit)";

        $response = Http::timeout(15)
            ->withBasicAuth($serverKey, '')
            ->post($snapBase, [
                'transaction_details' => [
                    'order_id' => $order->gateway_ref,
                    'gross_amount' => $order->amount_idr,
                ],
                'item_details' => [[
                    'id' => $itemId,
                    'price' => $order->amount_idr,
                    'quantity' => 1,
                    'name' => Str::limit($itemName, 50, ''),
                ]],
                'customer_details' => [
                    'first_name' => $user->name,
                    'email' => $user->email,
                ],
            ]);

        if ($response->successful()) {
            $redirectUrl = (string) ($response->json('redirect_url') ?? '');
            if ($redirectUrl !== '') {
                return $redirectUrl;
            }
        }

        throw new HttpException(502, 'Gagal membuat transaksi pembayaran Midtrans. Silakan coba lagi.');
    }
}
