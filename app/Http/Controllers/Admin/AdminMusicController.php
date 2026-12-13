<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Music\Actions\DownloadMusicFiles;
use App\Domain\Music\Actions\RefundMusicGeneration;
use App\Domain\Music\Dispatcher\MusicDispatcher;
use App\Domain\Music\Mugen\MugenApiException;
use App\Domain\Music\Mugen\MugenClient;
use App\Domain\Music\Settings\MusicSettingsService;
use App\Http\Controllers\Controller;
use App\Models\MusicAlbum;
use App\Models\MusicBlocklistTerm;
use App\Models\MusicGeneration;
use App\Models\MusicStylePreset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AdminMusicController extends Controller
{
    public function __construct(
        private readonly MusicSettingsService $settings,
        private readonly MugenClient $mugenClient,
        private readonly MusicDispatcher $dispatcher,
        private readonly DownloadMusicFiles $downloader,
        private readonly RefundMusicGeneration $refundAction,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function summaryPayload(): array
    {
        $this->settings->ensureDefaultSeedData();

        $totalGens = MusicGeneration::query()->count();
        $completedCount = MusicGeneration::query()->where('status', 'completed')->count();
        $failedCount = MusicGeneration::query()->whereIn('status', ['failed', 'blocked', 'cancelled'])->count();
        $activeCount = MusicGeneration::query()->whereIn('status', array_merge(['queued'], MusicGeneration::ACTIVE_MUGEN_STATUSES))->count();
        $totalCreditsUsed = (int) MusicGeneration::query()->whereNull('refunded_at')->sum('credit_cost');
        $costPerGenIdr = $this->settings->mugenCostPerGenerateIdr();
        $billableGenerations = MusicGeneration::query()->whereIn('status', ['pending', 'processing', 'downloading', 'completed', 'failed'])->whereNotNull('mugen_task_id')->count();

        return [
            'settings' => $this->settings->adminSummary(),
            'stats' => [
                'total_generations' => $totalGens,
                'completed_count' => $completedCount,
                'failed_count' => $failedCount,
                'active_count' => $activeCount,
                'albums_count' => MusicAlbum::query()->count(),
                'total_credits_used' => $totalCreditsUsed,
                'estimated_mugen_spend_idr' => $billableGenerations * $costPerGenIdr,
            ],
            'presets' => MusicStylePreset::query()->orderBy('sort_order')->orderBy('id')->get(),
            'blocklist' => MusicBlocklistTerm::query()->orderByDesc('id')->get(),
            'recent_generations' => MusicGeneration::query()
                ->with(['user:id,name,email', 'files:id,music_generation_id,asset_id,variant'])
                ->latest('id')
                ->limit(30)
                ->get()
                ->map(fn (MusicGeneration $g): array => [
                    'uuid' => $g->uuid,
                    'title' => $g->title,
                    'mode' => $g->mode,
                    'source' => $g->source,
                    'status' => $g->status,
                    'progress' => $g->progress,
                    'credit_cost' => $g->credit_cost,
                    'refunded_at' => $g->refunded_at?->toIso8601String(),
                    'mugen_task_id' => $g->mugen_task_id,
                    'error_message' => $g->error_message,
                    'files_count' => $g->files->whereNotNull('asset_id')->count(),
                    'user_email' => $g->user?->email,
                    'created_at' => $g->created_at?->toIso8601String(),
                ])
                ->values()
                ->all(),
        ];
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'api_key' => ['nullable', 'string', 'max:255'],
            'base_url' => ['nullable', 'url', 'max:255'],
            'enabled' => ['required', 'boolean'],
            'paused' => ['sometimes', 'boolean'],
            'max_parallel' => ['required', 'integer', 'min:1', 'max:2'],
            'credit_cost' => ['required', 'integer', 'min:1', 'max:100'],
            'mugen_cost_per_generate_idr' => ['required', 'integer', 'min:0', 'max:1000000'],
            'free_trial' => ['required', 'boolean'],
        ]);

        $this->settings->save($validated);

        return response()->json([
            'music_admin' => $this->summaryPayload(),
            'message' => 'Pengaturan MuGen Musik AI berhasil disimpan.',
        ]);
    }

    public function checkQuota(): JsonResponse
    {
        try {
            $me = $this->mugenClient->me();
            $this->settings->saveQuotaSnapshot($me);

            return response()->json([
                'quota' => $me,
                'music_admin' => $this->summaryPayload(),
                'message' => 'Kuota & status akun MuGen berhasil disinkronkan!',
            ]);
        } catch (MugenApiException $e) {
            return response()->json([
                'message' => 'Gagal mengecek /api/v1/me MuGen: '.$e->getMessage(),
            ], max(400, min(599, $e->statusCode ?: 502)));
        }
    }

    public function togglePause(Request $request): JsonResponse
    {
        if ($this->settings->isPaused()) {
            $this->settings->resume();
            $msg = 'Antrean MuGen dilanjutkan (Resume).';
        } else {
            $reason = trim((string) $request->input('reason', 'Dijeda manual oleh administrator.'));
            $this->settings->pause($reason);
            $msg = 'Antrean MuGen dijeda (Pause). Permintaan aktif tetap dipantau.';
        }

        return response()->json([
            'music_admin' => $this->summaryPayload(),
            'message' => $msg,
        ]);
    }

    public function dispatchTick(): JsonResponse
    {
        $result = $this->dispatcher->tick(dispatchNew: true);

        return response()->json([
            'tick' => $result,
            'music_admin' => $this->summaryPayload(),
            'message' => sprintf(
                'Tick selesai: submit %d, polling %d, selesai %d, gagal %d.',
                $result['submitted'],
                $result['polled'],
                $result['completed'],
                $result['failed'],
            ),
        ]);
    }

    public function storePreset(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:80'],
            'styles' => ['required', 'string', 'min:3', 'max:1900'],
            'description' => ['nullable', 'string', 'max:200'],
            'is_instrumental_default' => ['sometimes', 'boolean'],
        ]);

        MusicStylePreset::query()->create(array_merge($validated, [
            'is_instrumental_default' => (bool) ($validated['is_instrumental_default'] ?? false),
            'is_active' => true,
            'sort_order' => (int) MusicStylePreset::query()->max('sort_order') + 1,
        ]));

        return response()->json([
            'music_admin' => $this->summaryPayload(),
            'message' => 'Preset gaya musik ditambahkan.',
        ], 201);
    }

    public function destroyPreset(MusicStylePreset $preset): JsonResponse
    {
        $preset->delete();

        return response()->json([
            'music_admin' => $this->summaryPayload(),
            'message' => 'Preset gaya musik dihapus.',
        ]);
    }

    public function storeBlocklist(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'term' => ['required', 'string', 'min:2', 'max:120'],
            'type' => ['required', 'in:artist,nsfw,hate,violence,custom'],
            'action' => ['required', 'in:block,warn'],
        ]);

        MusicBlocklistTerm::query()->create(array_merge($validated, ['is_active' => true]));

        return response()->json([
            'music_admin' => $this->summaryPayload(),
            'message' => 'Kata moderasi ditambahkan ke blocklist.',
        ], 201);
    }

    public function destroyBlocklist(MusicBlocklistTerm $term): JsonResponse
    {
        $term->delete();

        return response()->json([
            'music_admin' => $this->summaryPayload(),
            'message' => 'Kata moderasi dihapus dari blocklist.',
        ]);
    }

    public function refundGeneration(MusicGeneration $generation): JsonResponse
    {
        $refunded = $this->refundAction->handle($generation, 'Refund manual oleh admin');
        if ($refunded && $generation->status !== 'completed') {
            $generation->forceFill(['status' => 'failed'])->save();
        }

        return response()->json([
            'music_admin' => $this->summaryPayload(),
            'message' => $refunded
                ? "Kredit ({$generation->credit_cost}) dikembalikan ke pengguna."
                : 'Tidak dapat melakukan refund (kredit 0 atau sudah pernah direfund).',
        ]);
    }

    public function retryDownload(MusicGeneration $generation): JsonResponse
    {
        try {
            $count = $this->downloader->handle($generation);

            return response()->json([
                'music_admin' => $this->summaryPayload(),
                'message' => "{$count} variasi audio berhasil diunduh ulang dari MuGen.",
            ]);
        } catch (MugenApiException $e) {
            return response()->json([
                'message' => 'Gagal unduh ulang dari MuGen: '.$e->getMessage(),
            ], max(400, min(599, $e->statusCode ?: 502)));
        }
    }
}
