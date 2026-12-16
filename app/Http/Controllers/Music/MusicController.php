<?php

declare(strict_types=1);

namespace App\Http\Controllers\Music;

use App\Domain\Music\Actions\CreateMusicGeneration;
use App\Domain\Music\Actions\DownloadMusicFiles;
use App\Domain\Music\Actions\RefundMusicGeneration;
use App\Domain\Music\Album\AlbumPlannerService;
use App\Domain\Music\Moderation\MusicPromptFilter;
use App\Domain\Music\Mugen\MugenApiException;
use App\Domain\Music\Mugen\MugenClient;
use App\Domain\Music\Settings\MusicSettingsService;
use App\Enums\AssetSource;
use App\Exceptions\InsufficientCreditsException;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\Language;
use App\Models\MusicAlbum;
use App\Models\MusicAlbumTrack;
use App\Models\MusicFile;
use App\Models\MusicGeneration;
use App\Models\MusicStylePreset;
use App\Models\Project;
use App\Models\User;
use App\Models\VisualStyle;
use App\Services\Studio\AssetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use ZipArchive;

final class MusicController extends Controller
{
    public function __construct(
        private readonly MusicSettingsService $settings,
        private readonly MusicPromptFilter $promptFilter,
        private readonly MugenClient $mugenClient,
        private readonly CreateMusicGeneration $createGeneration,
        private readonly DownloadMusicFiles $downloader,
        private readonly RefundMusicGeneration $refundAction,
        private readonly AlbumPlannerService $albumPlanner,
        private readonly AssetService $assetService,
    ) {
    }

    public function index(Request $request): Response
    {
        $this->settings->ensureDefaultSeedData();

        /** @var User $user */
        $user = $request->user();

        $projectUuid = trim((string) $request->query('project', ''));
        $linkedProject = null;
        if ($projectUuid !== '') {
            $proj = Project::query()->where('uuid', $projectUuid)->where('user_id', $user->id)->first();
            if ($proj !== null) {
                $linkedProject = [
                    'uuid' => $proj->uuid,
                    'title' => $proj->title,
                    'type' => $proj->type->value,
                ];
            }
        }

        $conn = $user->driveConnection;
        $mugenBackedUpCount = Asset::query()
            ->where('user_id', $user->id)
            ->where('source', AssetSource::Mugen)
            ->whereNotNull('drive_file_id')
            ->count();
        $mugenPendingBackupCount = Asset::query()
            ->where('user_id', $user->id)
            ->where('source', AssetSource::Mugen)
            ->whereNull('drive_file_id')
            ->whereNull('purged_from_vps_at')
            ->count();

        return Inertia::render('Music/Studio', [
            'music_config' => [
                'enabled' => $this->settings->isEnabled(),
                'paused' => $this->settings->isPaused(),
                'pause_reason' => $this->settings->pauseReason(),
                'has_api_key' => $this->settings->hasApiKey(),
                'credit_cost' => $this->settings->creditCost(),
                'free_trial' => $this->settings->freeTrialEnabled(),
            ],
            'drive_status' => [
                'oauth_configured' => ! empty(config('services.google.client_id')),
                'connected' => $conn !== null,
                'google_email' => $conn?->drive_email,
                'auto_backup' => $conn ? (bool) $conn->auto_backup : false,
                'retention_days' => $conn ? (int) $conn->retention_days : (int) config('studio.storage.drive_retention_days', 7),
                'backed_up_count' => $mugenBackedUpCount,
                'pending_backup_count' => $mugenPendingBackupCount,
            ],
            'presets' => MusicStylePreset::query()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get(['id', 'name', 'styles', 'description', 'is_instrumental_default']),
            'generations' => $this->serializeUserGenerations($user),
            'albums' => $this->serializeUserAlbums($user),
            'languages' => Language::query()->where('is_active', true)->orderBy('id')->get(['code', 'name']),
            'visual_styles' => VisualStyle::query()->where('is_active', true)->orderBy('sort')->get(['slug', 'name', 'icon', 'description']),
            'linked_project' => $linkedProject,
        ]);
    }

    public function listGenerations(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'generations' => $this->serializeUserGenerations($user),
            'credit_balance' => $user->fresh()?->credit_balance ?? $user->credit_balance,
        ]);
    }

    public function generateLyrics(Request $request): JsonResponse
    {
        /** @var array{prompt: string, title?: string|null} $validated */
        $validated = $request->validate([
            'prompt' => ['required', 'string', 'min:3', 'max:1000'],
            'title' => ['nullable', 'string', 'max:100'],
        ]);

        $mod = $this->promptFilter->inspect($validated);
        if (! $mod['allowed']) {
            return response()->json(['message' => $mod['reason']], 422);
        }

        try {
            $res = $this->mugenClient->generateLyrics($validated['prompt'], $validated['title'] ?? null);
            $lyrics = trim((string) ($res['lyrics'] ?? $res['text'] ?? $res['data']['lyrics'] ?? ''));

            if ($lyrics === '') {
                return response()->json(['message' => 'Lirik dari MuGen kosong. Silakan coba deskripsi lain.'], 502);
            }

            return response()->json([
                'lyrics' => $lyrics,
                'title' => $res['title'] ?? $validated['title'] ?? null,
            ]);
        } catch (MugenApiException $e) {
            return response()->json(['message' => $e->getMessage()], max(400, min(599, $e->statusCode ?: 502)));
        }
    }

    public function store(Request $request): JsonResponse
    {
        /** @var array{
         *     mode: string,
         *     title?: string|null,
         *     prompt?: string|null,
         *     lyrics?: string|null,
         *     styles?: string|null,
         *     is_instrumental?: bool,
         *     project_uuid?: string|null,
         *     album_track_uuid?: string|null,
         *     source?: string|null
         * } $validated */
        $validated = $request->validate([
            'mode' => ['required', 'in:prompt,lyrics'],
            'title' => ['nullable', 'string', 'max:100'],
            'prompt' => ['nullable', 'string', 'max:2000'],
            'lyrics' => ['nullable', 'string', 'max:5000'],
            'styles' => ['nullable', 'string', 'max:1900'],
            'is_instrumental' => ['sometimes', 'boolean'],
            'project_uuid' => ['nullable', 'uuid'],
            'album_track_uuid' => ['nullable', 'uuid'],
            'source' => ['nullable', 'in:manual,from_script,album'],
        ]);

        /** @var User $user */
        $user = $request->user();

        $project = null;
        if (! empty($validated['project_uuid'])) {
            $project = Project::query()->where('uuid', $validated['project_uuid'])->firstOrFail();
            Gate::authorize('view', $project);
        }

        $track = null;
        if (! empty($validated['album_track_uuid'])) {
            $track = MusicAlbumTrack::query()->with('album')->where('uuid', $validated['album_track_uuid'])->firstOrFail();
            Gate::authorize('view', $track->album);
        }

        try {
            $generation = $this->createGeneration->handle($user, $validated, $project, $track);

            return response()->json([
                'generation' => $this->serializeGeneration($generation),
                'credit_balance' => $user->fresh()?->credit_balance ?? $user->credit_balance,
                'message' => 'Permintaan lagu masuk antrean MuGen. Dua variasi MP3 akan siap dalam 1–3 menit.',
            ], 201);
        } catch (InsufficientCreditsException $e) {
            return response()->json([
                'message' => "Saldo kredit tidak mencukupi (butuh {$e->required}, tersedia {$e->available}).",
                'required' => $e->required,
                'available' => $e->available,
            ], 402);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function show(MusicGeneration $generation): JsonResponse
    {
        Gate::authorize('view', $generation);
        $generation->load('files.asset');

        return response()->json([
            'generation' => $this->serializeGeneration($generation),
        ]);
    }

    public function retryDownload(MusicGeneration $generation): JsonResponse
    {
        Gate::authorize('update', $generation);

        try {
            $count = $this->downloader->handle($generation);
            $fresh = $generation->fresh('files.asset') ?? $generation;

            return response()->json([
                'generation' => $this->serializeGeneration($fresh),
                'downloaded_count' => $count,
                'message' => "{$count} variasi audio berhasil diunduh dari MuGen.",
            ]);
        } catch (MugenApiException $e) {
            $fresh = $generation->fresh('files.asset') ?? $generation;

            return response()->json([
                'generation' => $this->serializeGeneration($fresh),
                'message' => 'Gagal mengunduh ulang dari MuGen: '.$e->getMessage(),
            ], max(400, min(599, $e->statusCode ?: 502)));
        }
    }

    public function destroy(MusicGeneration $generation): JsonResponse
    {
        Gate::authorize('delete', $generation);

        if ($generation->status === 'queued') {
            $generation->forceFill([
                'status' => 'cancelled',
                'error_message' => 'Dibatalkan oleh pengguna sebelum diproses MuGen.',
            ])->save();
            $this->refundAction->handle($generation, 'Dibatalkan pengguna');

            return response()->json([
                'message' => 'Antrean lagu dibatalkan dan kredit dikembalikan.',
                'credit_balance' => $generation->user->fresh()?->credit_balance ?? 0,
            ]);
        }

        if ($generation->isActive()) {
            return response()->json([
                'message' => 'Lagu sedang diproses MuGen dan tidak dapat dihapus sebelum selesai.',
            ], 409);
        }

        $generation->delete();

        return response()->json(['message' => 'Riwayat generasi lagu dihapus.']);
    }

    public function suggestFromProject(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('view', $project);

        /** @var User $user */
        $user = $request->user();
        $suggestion = $this->albumPlanner->suggestMusicBriefForProject($user, $project);

        return response()->json([
            'suggestion' => $suggestion,
        ]);
    }

    public function attachToProjectBgm(Request $request, Project $project, MusicFile $musicFile): JsonResponse
    {
        Gate::authorize('update', $project);
        $musicFile->loadMissing(['generation', 'asset']);

        if ($musicFile->generation === null || $musicFile->generation->user_id !== $request->user()->id) {
            abort(403);
        }

        if ($musicFile->asset === null) {
            return response()->json(['message' => 'Berkas audio belum selesai diunduh.'], 422);
        }

        $project->forceFill([
            'custom_bgm_asset_id' => $musicFile->asset->id,
        ])->save();

        $hasVocals = ! $musicFile->generation->is_instrumental;

        return response()->json([
            'bgm_url' => $this->assetService->signedUrl($musicFile->asset),
            'bgm_title' => $musicFile->generation->title,
            'has_vocals' => $hasVocals,
            'warning' => $hasVocals
                ? 'Perhatian: Musik ini mengandung vokal dan dapat bertabrakan dengan suara Voice Over. Disarankan mengecilkan volume BGM (<20%) atau gunakan musik instrumental.'
                : null,
            'message' => "Musik AI '{$musicFile->generation->title}' terpasang sebagai BGM proyek!",
        ]);
    }

    public function downloadAllZip(Request $request): SymfonyResponse
    {
        /** @var User $user */
        $user = $request->user();
        $scope = $request->query('scope') === 'today' ? 'today' : 'all';

        $query = MusicGeneration::query()
            ->with(['files.asset'])
            ->where('user_id', $user->id)
            ->where('status', 'completed')
            ->orderByDesc('id');

        if ($scope === 'today') {
            $query->where('created_at', '>=', now()->startOfDay());
        }

        $generations = $query->limit(50)->get();
        if ($generations->isEmpty()) {
            return response()->json(['message' => 'Belum ada lagu selesai yang bisa diunduh.'], 422);
        }

        if (! class_exists(ZipArchive::class)) {
            return response()->json(['message' => 'Ekstensi PHP ZipArchive belum aktif di server.'], 500);
        }

        $tmpDir = storage_path('app/private');
        File::ensureDirectoryExists($tmpDir);
        $zipPath = $tmpDir.'/music_pack_'.Str::uuid().'.zip';

        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            return response()->json(['message' => 'Gagal membuat arsip ZIP sementara.'], 500);
        }

        $added = 0;
        $counter = 1;
        foreach ($generations as $gen) {
            $safeTitle = Str::slug((string) ($gen->title ?: 'lagu_ai'), '_');
            foreach ($gen->files as $file) {
                $asset = $file->asset;
                if ($asset === null) {
                    continue;
                }
                $disk = Storage::disk($asset->disk);
                if (! $disk->exists($asset->path)) {
                    continue;
                }
                $entryName = sprintf('%02d_%s_v%d.mp3', $counter, substr($safeTitle, 0, 50), $file->variant);
                $zip->addFromString($entryName, (string) $disk->get($asset->path));
                $added++;
            }
            $counter++;
        }
        $zip->close();

        if ($added === 0) {
            @unlink($zipPath);

            return response()->json([
                'message' => 'File MP3 lokal sudah dipindahkan ke Google Drive atau belum tersedia di server.',
            ], 422);
        }

        $zipFilename = $scope === 'today'
            ? 'musik_ai_hari_ini_'.now()->format('Ymd').'.zip'
            : 'pustaka_musik_ai_'.now()->format('Ymd').'.zip';

        return response()->download($zipPath, $zipFilename, [
            'Content-Type' => 'application/zip',
        ])->deleteFileAfterSend(true);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function serializeUserGenerations(User $user): array
    {
        $rows = MusicGeneration::query()
            ->with(['files.asset', 'project:id,uuid,title'])
            ->where('user_id', $user->id)
            ->latest('id')
            ->limit(40)
            ->get();

        return $rows->map(fn (MusicGeneration $g): array => $this->serializeGeneration($g))->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeGeneration(MusicGeneration $g): array
    {
        $g->loadMissing(['files.asset', 'project:id,uuid,title']);

        return [
            'uuid' => $g->uuid,
            'mode' => $g->mode,
            'title' => $g->title,
            'prompt' => $g->prompt,
            'lyrics' => $g->lyrics,
            'styles' => $g->styles,
            'is_instrumental' => $g->is_instrumental,
            'source' => $g->source,
            'status' => $g->status,
            'progress' => $g->progress,
            'credit_cost' => $g->credit_cost,
            'refunded_at' => $g->refunded_at?->toIso8601String(),
            'error_message' => $g->error_message,
            'created_at' => $g->created_at?->toIso8601String(),
            'completed_at' => $g->completed_at?->toIso8601String(),
            'project' => $g->project ? ['uuid' => $g->project->uuid, 'title' => $g->project->title] : null,
            'files' => $g->files->map(fn (MusicFile $f): array => [
                'id' => $f->id,
                'uuid' => $f->uuid,
                'variant' => $f->variant,
                'duration_seconds' => $f->duration_seconds,
                'size_bytes' => $f->size_bytes,
                'url' => $f->asset ? $this->assetService->signedUrl($f->asset) : null,
                'drive_backed_up' => $f->asset !== null && ! empty($f->asset->drive_file_id),
                'drive_web_url' => $f->asset?->drive_web_url,
                'archived_to_drive' => $f->asset !== null && $f->asset->isArchivedToDrive(),
            ])->values()->all(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function serializeUserAlbums(User $user): array
    {
        $tz = (string) config('studio.timezone', 'Asia/Jakarta');

        return MusicAlbum::query()
            ->with('compiledAsset')
            ->withCount([
                'tracks',
                'tracks as audio_ready_count' => fn ($q) => $q->whereNotNull('selected_music_file_id'),
                'tracks as mv_ready_count' => fn ($q) => $q->whereNotNull('rendered_clip_asset_id'),
            ])
            ->where('user_id', $user->id)
            ->latest('id')
            ->limit(30)
            ->get()
            ->map(fn (MusicAlbum $a): array => [
                'uuid' => $a->uuid,
                'title' => $a->title,
                'theme_idea' => $a->theme_idea,
                'genre' => $a->genre,
                'aspect_ratio' => $a->aspect_ratio,
                'track_count' => $a->track_count,
                'tracks_count' => $a->tracks_count,
                'audio_ready_count' => (int) ($a->audio_ready_count ?? 0),
                'mv_ready_count' => (int) ($a->mv_ready_count ?? 0),
                'status' => $a->status,
                'compiled_url' => $a->compiledAsset ? $this->assetService->signedUrl($a->compiledAsset) : null,
                'created_at' => $a->created_at?->toIso8601String(),
                'created_label' => $a->created_at ? $a->created_at->timezone($tz)->format('d M Y, H:i').' WIB' : null,
            ])
            ->values()
            ->all();
    }
}
