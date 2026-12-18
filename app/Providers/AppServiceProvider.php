<?php

declare(strict_types=1);

namespace App\Providers;

use App\Enums\GenerationJobStatus;
use App\Models\GenerationJob;
use App\Models\SiteSetting;
use App\Services\Storage\GoogleOAuthSettingsService;
use App\Providers\Ai\CloudflareImageProvider;
use App\Providers\Ai\Contracts\ImageProvider;
use App\Providers\Ai\Contracts\TextProvider;
use App\Providers\Ai\Contracts\TtsProvider;
use App\Providers\Ai\Contracts\VideoProvider;
use App\Providers\Ai\GeminiProvider;
use App\Providers\Ai\KieVideoProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Pennant\Feature;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(TextProvider::class, GeminiProvider::class);
        $this->app->bind(TtsProvider::class, GeminiProvider::class);
        $this->app->bind(ImageProvider::class, CloudflareImageProvider::class);
        $this->app->bind(VideoProvider::class, KieVideoProvider::class);
    }

    public function boot(): void
    {
        GoogleOAuthSettingsService::applyConfig();

        Feature::define('pro-generation', function (): bool {
            $setting = SiteSetting::getValue('pro_generation_enabled', ['enabled' => true]);

            return is_array($setting) ? (bool) ($setting['enabled'] ?? true) : true;
        });
        RateLimiter::for('login', function (Request $request): Limit {
            return Limit::perMinute(10)->by($request->ip() ?: 'unknown');
        });

        RateLimiter::for('api', function (Request $request): Limit {
            return Limit::perMinute(300)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'unknown'));
        });

        RateLimiter::for('media', function (Request $request): Limit {
            return Limit::perMinute(1500)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'unknown'));
        });

        RateLimiter::for('generate', function (Request $request): Limit {
            return Limit::perMinute(30)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'unknown'));
        });

        RateLimiter::for('topup', function (Request $request): Limit {
            return Limit::perHour(5)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'unknown'));
        });

        Queue::failing(function (JobFailed $event): void {
            $payload = $event->job->payload();
            $serialized = $payload['data']['command'] ?? null;
            if (! is_string($serialized)) {
                return;
            }
            if (preg_match('/generationJobId";i:(\d+);/', $serialized, $m) === 1) {
                $genJob = GenerationJob::query()->find((int) $m[1]);
                if ($genJob !== null && in_array($genJob->status, [GenerationJobStatus::Queued, GenerationJobStatus::Running], true)) {
                    $msg = $event->exception->getMessage();
                    $genJob->forceFill([
                        'status' => GenerationJobStatus::Failed,
                        'error_code' => 'QUEUE_FAILED',
                        'error_message' => str_contains(strtolower($msg), 'database is locked')
                            ? 'Antrean server sibuk sementara (database lock). Silakan klik ulang tombol proses.'
                            : mb_substr($msg, 0, 280),
                        'finished_at' => now(),
                    ])->save();
                }
            }
        });
    }
}
