<?php

declare(strict_types=1);

namespace App\Services\Render;

use App\Enums\CreditReason;
use App\Exceptions\InsufficientCreditsException;
use App\Models\Project;
use App\Models\RenderUsage;
use App\Models\User;
use App\Services\Credits\CreditService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class RenderQuotaService
{
    public function __construct(
        private readonly CreditService $creditService,
    ) {
    }

    /**
     * @return array{
     *   allowed: bool,
     *   free_left: int,
     *   cost: int,
     *   has_guarantee: bool,
     *   authorize_token: string|null,
     *   reason: string|null
     * }
     */
    public function authorize(User $user, Project $project): array
    {
        $tz = (string) config('studio.timezone', 'Asia/Jakarta');
        $todayWib = Carbon::now($tz)->toDateString();
        $freePerDay = (int) config('studio.render.free_per_day', 2);
        $extraCost = (int) config('studio.credits.extra_render_cost', 14);

        $usedFreeToday = RenderUsage::query()
            ->where('user_id', $user->id)
            ->where('rendered_on', $todayWib)
            ->where('was_free', true)
            ->count();

        $freeLeft = max(0, $freePerDay - $usedFreeToday);
        $hasGuarantee = $this->hasProjectGuarantee($project);

        $cost = ($freeLeft > 0 || $hasGuarantee) ? 0 : $extraCost;

        if ($cost > 0 && $user->credit_balance < $cost) {
            return [
                'allowed' => false,
                'free_left' => $freeLeft,
                'cost' => $cost,
                'has_guarantee' => $hasGuarantee,
                'authorize_token' => null,
                'reason' => 'INSUFFICIENT_CREDITS',
            ];
        }

        $token = $this->issueToken($user, $project, $freeLeft > 0, $cost, $todayWib);

        return [
            'allowed' => true,
            'free_left' => $freeLeft,
            'cost' => $cost,
            'has_guarantee' => $hasGuarantee,
            'authorize_token' => $token,
            'reason' => null,
        ];
    }

    public function complete(
        User $user,
        string $authorizeToken,
        string $outputAspect,
        int $durationMs,
    ): RenderUsage {
        $claims = $this->verifyToken($authorizeToken, $user);
        $jti = (string) $claims['jti'];

        if (Cache::has("render_token_used:{$jti}")) {
            throw new HttpException(422, 'Token render ini sudah pernah digunakan.');
        }

        $project = Project::query()
            ->where('id', (int) $claims['project_id'])
            ->where('user_id', $user->id)
            ->firstOrFail();

        $tz = (string) config('studio.timezone', 'Asia/Jakarta');
        $renderedOn = Carbon::now($tz)->toDateString();
        $wasFree = (bool) $claims['was_free'];
        $cost = (int) $claims['cost'];

        return DB::transaction(function () use ($user, $project, $jti, $renderedOn, $wasFree, $cost, $outputAspect, $durationMs): RenderUsage {
            // Re-check free quota at completion time in case user rendered concurrently.
            $freePerDay = (int) config('studio.render.free_per_day', 2);
            $extraCost = (int) config('studio.credits.extra_render_cost', 14);
            $hasGuarantee = $this->hasProjectGuarantee($project);

            if ($wasFree && ! $hasGuarantee) {
                $usedFreeToday = RenderUsage::query()
                    ->where('user_id', $user->id)
                    ->where('rendered_on', $renderedOn)
                    ->where('was_free', true)
                    ->count();

                if ($usedFreeToday >= $freePerDay) {
                    $wasFree = false;
                    $cost = $extraCost;
                }
            }

            $ledgerId = null;
            if (! $wasFree && ! $hasGuarantee && $cost > 0) {
                $ledger = $this->creditService->charge(
                    user: $user,
                    amount: $cost,
                    reason: CreditReason::RenderExtra,
                    idempotencyKey: "render:{$jti}",
                    refType: 'project',
                    refId: $project->id,
                    note: "Render MP4 proyek: {$project->title}",
                );
                $ledgerId = $ledger->id;
            }

            $usage = RenderUsage::query()->create([
                'user_id' => $user->id,
                'project_id' => $project->id,
                'rendered_on' => $renderedOn,
                'was_free' => $wasFree,
                'credit_ledger_id' => $ledgerId,
                'output_aspect' => $outputAspect,
                'duration_ms' => max(0, $durationMs),
                'created_at' => now(),
            ]);

            Cache::put("render_token_used:{$jti}", true, now()->addHours(2));

            return $usage;
        });
    }

    public function hasProjectGuarantee(Project $project): bool
    {
        if (! DB::getSchemaBuilder()->hasTable('project_render_guarantee')) {
            return false;
        }

        return DB::table('project_render_guarantee')
            ->where('project_id', $project->id)
            ->exists();
    }

    private function issueToken(User $user, Project $project, bool $wasFree, int $cost, string $renderedOn): string
    {
        $ttlMinutes = (int) config('studio.render.authorize_token_ttl_minutes', 30);
        $header = $this->b64Url((string) json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $payload = $this->b64Url((string) json_encode([
            'jti' => (string) Str::uuid(),
            'sub' => $user->id,
            'project_id' => $project->id,
            'was_free' => $wasFree,
            'cost' => $cost,
            'rendered_on' => $renderedOn,
            'iat' => now()->timestamp,
            'exp' => now()->addMinutes($ttlMinutes)->timestamp,
        ]));

        $signature = $this->b64Url(hash_hmac('sha256', "{$header}.{$payload}", $this->signingKey(), true));

        return "{$header}.{$payload}.{$signature}";
    }

    /**
     * @return array<string, mixed>
     */
    private function verifyToken(string $token, User $user): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw new HttpException(403, 'Token otorisasi render tidak valid.');
        }

        [$header, $payload, $sig] = $parts;
        $expected = $this->b64Url(hash_hmac('sha256', "{$header}.{$payload}", $this->signingKey(), true));

        if (! hash_equals($expected, $sig)) {
            throw new HttpException(403, 'Tanda tangan token render tidak valid.');
        }

        $decoded = json_decode($this->b64UrlDecode($payload), true);
        if (! is_array($decoded)) {
            throw new HttpException(403, 'Payload token render rusak.');
        }

        if ((int) ($decoded['sub'] ?? 0) !== $user->id) {
            throw new HttpException(403, 'Token render tidak sesuai dengan pengguna.');
        }

        if ((int) ($decoded['exp'] ?? 0) < now()->timestamp) {
            throw new HttpException(403, 'Token otorisasi render sudah kedaluwarsa. Silakan minta izin render ulang.');
        }

        return $decoded;
    }

    private function signingKey(): string
    {
        $key = (string) config('app.key', 'sinema-studio-fallback-key');
        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);
            if ($decoded !== false) {
                return $decoded;
            }
        }

        return $key;
    }

    private function b64Url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function b64UrlDecode(string $data): string
    {
        $padded = strtr($data, '-_', '+/');
        $mod = strlen($padded) % 4;
        if ($mod > 0) {
            $padded .= str_repeat('=', 4 - $mod);
        }

        return (string) base64_decode($padded, true);
    }

    public function remainingFreeToday(User $user): int
    {
        $tz = (string) config('studio.timezone', 'Asia/Jakarta');
        $todayWib = Carbon::now($tz)->toDateString();
        $freePerDay = (int) config('studio.render.free_per_day', 2);

        $used = RenderUsage::query()
            ->where('user_id', $user->id)
            ->where('rendered_on', $todayWib)
            ->where('was_free', true)
            ->count();

        return max(0, $freePerDay - $used);
    }

    /**
     * Purchase one-time Render Guarantee for a project (14 credits).
     */
    public function purchaseGuarantee(User $user, Project $project): void
    {
        if ($this->hasProjectGuarantee($project)) {
            return;
        }

        $cost = (int) config('studio.credits.render_guarantee_cost', 14);
        if ($user->credit_balance < $cost) {
            throw new InsufficientCreditsException($cost, $user->credit_balance);
        }

        DB::transaction(function () use ($user, $project, $cost): void {
            $ledger = $this->creditService->charge(
                user: $user,
                amount: $cost,
                reason: CreditReason::RenderGuarantee,
                idempotencyKey: "guarantee:{$project->id}",
                refType: 'project',
                refId: $project->id,
                note: "Garansi Render proyek: {$project->title}",
            );

            DB::table('project_render_guarantee')->insert([
                'project_id' => $project->id,
                'user_id' => $user->id,
                'credit_ledger_id' => $ledger->id,
                'paid_at' => now(),
            ]);
        });
    }
}
