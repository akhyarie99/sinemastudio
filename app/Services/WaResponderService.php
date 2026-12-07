<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

final class WaResponderService
{
    private string $baseUrl;

    private ?string $token;

    public function __construct()
    {
        $base = config('services.wa_responder.base_url', 'https://crm.waresponder.com/api/v1');
        $this->baseUrl = is_string($base) && $base !== '' ? rtrim($base, '/') : 'https://crm.waresponder.com/api/v1';

        $tok = config('services.wa_responder.token');
        $this->token = is_string($tok) && $tok !== '' ? $tok : null;
    }

    /**
     * Send WhatsApp text message via crm.waresponder.com gateway.
     *
     * @return array{success: bool, status?: int, simulated?: bool, message?: string, data?: mixed, error?: string|null}
     */
    public function sendMessage(string $phone, string $message): array
    {
        $normalizedPhone = self::normalizePhoneNumber($phone);
        if ($normalizedPhone === '') {
            return ['success' => false, 'error' => 'Nomor WhatsApp tidak valid.'];
        }

        return $this->request('post', '/messages/send', [
            'type' => 'text',
            'phone' => $normalizedPhone,
            'message' => $message,
            'text' => $message,
        ]);
    }

    /**
     * Check connected WhatsApp gateway sessions/device status.
     *
     * @return array{success: bool, connected?: bool, sessions?: mixed, status?: int, simulated?: bool, error?: string|null}
     */
    public function getDeviceStatus(): array
    {
        $res = $this->request('get', '/sessions');
        if ($res['success'] && is_array($res['data'] ?? null)) {
            $hasConnected = false;
            foreach ($res['data'] as $session) {
                if (is_array($session) && ($session['status'] ?? '') === 'connected') {
                    $hasConnected = true;
                    break;
                }
            }

            return [
                'success' => true,
                'connected' => $hasConnected,
                'sessions' => $res['data'],
            ];
        }

        return $this->request('get', '/device/status');
    }

    /**
     * Normalize Indonesian/international phone number into 628... format.
     */
    public static function normalizePhoneNumber(?string $phone): string
    {
        if ($phone === null || trim($phone) === '') {
            return '';
        }

        $cleaned = preg_replace('/[^0-9]/', '', $phone) ?? '';
        if ($cleaned === '') {
            return '';
        }

        while (str_starts_with($cleaned, '6262')) {
            $cleaned = substr($cleaned, 2);
        }

        if (str_starts_with($cleaned, '0')) {
            $cleaned = '62'.substr($cleaned, 1);
        } elseif (str_starts_with($cleaned, '8')) {
            $cleaned = '62'.$cleaned;
        }

        return $cleaned;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{success: bool, status?: int, simulated?: bool, message?: string, data?: mixed, error?: string|null}
     */
    private function request(string $method, string $endpoint, array $payload = []): array
    {
        if ($this->token === null) {
            Log::info('WaResponderService: WA_RESPONDER_TOKEN belum diatur, pengiriman disimulasikan.', [
                'endpoint' => $endpoint,
            ]);

            return [
                'success' => true,
                'simulated' => true,
                'message' => 'Simulated: WA_RESPONDER_TOKEN belum diatur',
            ];
        }

        try {
            $client = Http::withHeaders([
                'X-API-Key' => $this->token,
                'Authorization' => 'Bearer '.$this->token,
                'Accept' => 'application/json',
            ])
                ->baseUrl($this->baseUrl)
                ->timeout(15);

            $response = $method === 'get'
                ? $client->get($endpoint, $payload)
                : $client->post($endpoint, $payload);

            return [
                'success' => $response->successful(),
                'status' => $response->status(),
                'data' => $response->json(),
                'error' => $response->successful() ? null : ('HTTP '.$response->status()),
            ];
        } catch (Throwable $e) {
            Log::error('WaResponderService request failed: '.$e->getMessage());

            return [
                'success' => false,
                'error' => $e->getMessage(),
            ];
        }
    }
}
