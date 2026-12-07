<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\SiteSetting;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Laravel\Pennant\Feature;

final class ProviderBalanceCommand extends Command
{
    protected $signature = 'provider:balance';

    protected $description = 'Memantau saldo platform Kie.ai dan menonaktifkan fitur Pro otomatis jika di bawah ambang batas';

    public function handle(): int
    {
        $apiKey = trim((string) config('services.kie.api_key', ''));
        if ($apiKey === '') {
            $this->line('KIE_API_KEY belum diset; pemantauan saldo dilewati.');

            return self::SUCCESS;
        }

        $baseUrl = rtrim((string) config('services.kie.base_url', 'https://api.kie.ai'), '/');
        $threshold = (int) config('studio.providers.kie_balance_alert_threshold', 50);

        $response = Http::timeout(15)
            ->withToken($apiKey)
            ->get("{$baseUrl}/v1/account/credits");

        if ($response->failed()) {
            Log::warning('Failed to query Kie.ai balance', ['status' => $response->status()]);

            return self::FAILURE;
        }

        $balance = (float) ($response->json('data.balance') ?? $response->json('balance') ?? 0);

        if ($balance < $threshold) {
            Log::critical('Kie.ai provider balance below threshold! Disabling pro-generation.', [
                'balance' => $balance,
                'threshold' => $threshold,
            ]);

            SiteSetting::setValue('pro_generation_enabled', [
                'enabled' => false,
                'balance' => $balance,
                'threshold' => $threshold,
            ]);
            Feature::purge('pro-generation');
            Feature::flushCache();

            $this->warn("Saldo Kie.ai ({$balance}) di bawah ambang {$threshold}. Fitur Pro dinonaktifkan.");

            return self::SUCCESS;
        }

        SiteSetting::setValue('pro_generation_enabled', [
            'enabled' => true,
            'balance' => $balance,
            'threshold' => $threshold,
        ]);
        Feature::purge('pro-generation');
        Feature::flushCache();

        $this->info("Saldo Kie.ai aman: {$balance}");

        return self::SUCCESS;
    }
}
