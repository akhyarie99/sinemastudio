<?php

declare(strict_types=1);

namespace App\Http\Controllers\Visualizer;

use App\Enums\AssetKind;
use App\Enums\ProjectType;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\MusicFile;
use App\Models\Project;
use App\Models\User;
use App\Services\Render\RenderQuotaService;
use App\Services\Storage\AssetFilenameResolver;
use App\Services\Storage\DriveArchiveService;
use App\Services\Studio\AssetService;
use App\Services\Visualizer\QuranAyahService;
use App\Services\Visualizer\VisualizerSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class VisualizerController extends Controller
{
    public function __construct(
        private readonly AssetService $assetService,
        private readonly RenderQuotaService $renderQuotaService,
        private readonly VisualizerSyncService $syncService,
        private readonly QuranAyahService $quranService,
        private readonly DriveArchiveService $driveArchive,
        private readonly AssetFilenameResolver $filenameResolver,
    ) {
    }

    public function show(Request $request, Project $project): Response
    {
        Gate::authorize('view', $project);

        if ($project->type !== ProjectType::Visualizer) {
            abort(404);
        }

        /** @var User $user */
        $user = $request->user();
        $settings = $project->render_settings ?? [];

        $audioUrl = null;
        $audioName = null;
        $audioDurationMs = (int) ($settings['visualizer_audio_duration_ms'] ?? 0);
        if (! empty($settings['visualizer_audio_asset_uuid'])) {
            $audioAsset = Asset::query()
                ->where('uuid', (string) $settings['visualizer_audio_asset_uuid'])
                ->where('user_id', $user->id)
                ->first();
            if ($audioAsset !== null) {
                if ($audioAsset->isArchivedToDrive()) {
                    try {
                        $this->driveArchive->restoreAssetFromDrive($audioAsset);
                        $audioAsset->refresh();
                    } catch (\Throwable) {
                        // Fall back cleanly if Drive restore is unavailable
                    }
                }
                $audioUrl = $this->assetService->signedUrl($audioAsset);
                $audioName = (string) ($settings['visualizer_audio_name'] ?? $this->filenameResolver->resolveFilename($audioAsset));
                $audioDurationMs = (int) ($audioAsset->duration_ms ?? $audioDurationMs);
            }
        }

        $logoUrl = null;
        if (! empty($settings['visualizer_logo_asset_uuid'])) {
            $logoAsset = Asset::query()
                ->where('uuid', (string) $settings['visualizer_logo_asset_uuid'])
                ->where('user_id', $user->id)
                ->first();
            if ($logoAsset !== null) {
                $logoUrl = $this->assetService->signedUrl($logoAsset);
            }
        }

        $bgMedia = [];
        $rawMedia = is_array($settings['visualizer_media'] ?? null) ? $settings['visualizer_media'] : [];
        foreach ($rawMedia as $item) {
            if (! is_array($item) || empty($item['asset_uuid'])) {
                continue;
            }
            $asset = Asset::query()
                ->where('uuid', (string) $item['asset_uuid'])
                ->where('user_id', $user->id)
                ->first();
            if ($asset === null) {
                continue;
            }
            $bgMedia[] = [
                'asset_uuid' => $asset->uuid,
                'name' => (string) ($item['name'] ?? basename($asset->path)),
                'is_video' => $asset->kind === AssetKind::Video,
                'url' => $this->assetService->signedUrl($asset),
                'tx' => (string) ($item['tx'] ?? 'global'),
                'td' => (float) ($item['td'] ?? 0),
            ];
        }

        $mugenFiles = MusicFile::query()
            ->whereHas('generation', fn ($q) => $q->where('user_id', $user->id)->where('status', 'completed'))
            ->with(['asset', 'generation.albumTrack.album:id,title'])
            ->latest('id')
            ->limit(80)
            ->get()
            ->filter(fn (MusicFile $f): bool => $f->asset !== null);

        $musicAssetIds = [];
        $generatedAudios = [];
        foreach ($mugenFiles as $mf) {
            $asset = $mf->asset;
            $gen = $mf->generation;
            if ($asset === null || $gen === null) {
                continue;
            }
            $musicAssetIds[] = $asset->id;
            $track = $gen->albumTrack;
            $albumTitle = trim((string) ($track?->album?->title ?? ''));
            $songTitle = trim((string) ($track?->title ?: $gen->title ?: 'Lagu AI'));
            $prefix = $albumTitle !== ''
                ? "[{$albumTitle} #" . str_pad((string) max(1, (int) ($track?->position ?? 1)), 2, '0', STR_PAD_LEFT) . '] '
                : '';

            $generatedAudios[] = [
                'asset_uuid' => $asset->uuid,
                'label' => "{$prefix}{$songTitle} (V{$mf->variant})",
                'group' => $albumTitle !== '' ? 'Album Musik AI' : 'Musik AI Satuan',
                'duration_seconds' => $mf->duration_seconds ?: ($asset->duration_ms ? (int) round($asset->duration_ms / 1000) : null),
                'archived_to_drive' => $asset->isArchivedToDrive(),
            ];
        }

        $otherAudioQuery = Asset::query()
            ->where('user_id', $user->id)
            ->whereIn('kind', [AssetKind::Audio->value, AssetKind::Bgm->value])
            ->with('project:id,title')
            ->latest('id')
            ->limit(50);
        if ($musicAssetIds !== []) {
            $otherAudioQuery->whereNotIn('id', $musicAssetIds);
        }

        foreach ($otherAudioQuery->get() as $otherAsset) {
            $resolvedName = $this->filenameResolver->resolveFilename($otherAsset);
            $cleanLabel = str_replace('_', ' ', (string) pathinfo($resolvedName, PATHINFO_FILENAME));
            $generatedAudios[] = [
                'asset_uuid' => $otherAsset->uuid,
                'label' => $cleanLabel !== '' ? $cleanLabel : basename($otherAsset->path),
                'group' => $otherAsset->source->value === 'tts' ? 'VO / Suara AI' : 'Audio / Upload Lainnya',
                'duration_seconds' => $otherAsset->duration_ms ? (int) round($otherAsset->duration_ms / 1000) : null,
                'archived_to_drive' => $otherAsset->isArchivedToDrive(),
            ];
        }

        return Inertia::render('Visualizer/Studio', [
            'project' => $project,
            'initial_state' => is_array($settings['visualizer_state'] ?? null) ? $settings['visualizer_state'] : null,
            'audio_url' => $audioUrl,
            'audio_name' => $audioName,
            'audio_duration_ms' => $audioDurationMs,
            'logo_url' => $logoUrl,
            'bg_media' => $bgMedia,
            'generated_audios' => $generatedAudios,
            'free_renders_left' => $this->renderQuotaService->remainingFreeToday($user),
        ]);
    }

    public function saveState(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        if ($project->type !== ProjectType::Visualizer) {
            abort(404);
        }

        /** @var array{title?: string|null, aspect_ratio?: string|null, state: array<string, mixed>, bg_media?: list<array<string, mixed>>} $validated */
        $validated = $request->validate([
            'title' => ['nullable', 'string', 'max:200'],
            'aspect_ratio' => ['nullable', Rule::in(['16:9', '9:16', '1:1', '4:5', '4:3'])],
            'state' => ['required', 'array'],
            'bg_media' => ['nullable', 'array'],
        ]);

        $state = $validated['state'];
        foreach (['lyr', 'tt1', 'tt2'] as $stringKey) {
            if (! array_key_exists($stringKey, $state) || $state[$stringKey] === null) {
                $state[$stringKey] = '';
            }
        }

        $settings = $project->render_settings ?? [];
        $settings['visualizer_state'] = $state;

        if (isset($validated['bg_media'])) {
            $cleanMedia = [];
            foreach ($validated['bg_media'] as $item) {
                if (! empty($item['asset_uuid'])) {
                    $cleanMedia[] = [
                        'asset_uuid' => (string) $item['asset_uuid'],
                        'name' => Str::limit((string) ($item['name'] ?? 'media'), 120, ''),
                        'tx' => (string) ($item['tx'] ?? 'global'),
                        'td' => (float) ($item['td'] ?? 0),
                    ];
                }
            }
            $settings['visualizer_media'] = $cleanMedia;
        }

        $nextTitle = trim((string) ($validated['title'] ?? ''));
        $project->forceFill([
            'title' => $nextTitle !== '' ? $nextTitle : $project->title,
            'aspect_ratio' => $validated['aspect_ratio'] ?? $project->aspect_ratio,
            'render_settings' => $settings,
        ])->save();

        return response()->json([
            'message' => 'Pengaturan visualizer tersimpan.',
            'title' => $project->title,
        ]);
    }

    public function uploadAudio(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        if ($project->type !== ProjectType::Visualizer) {
            abort(404);
        }

        /** @var array{audio: \Illuminate\Http\UploadedFile, duration_ms?: int|null} $validated */
        $validated = $request->validate([
            'audio' => ['required', 'file', 'max:20480'],
            'duration_ms' => ['nullable', 'integer', 'min:500', 'max:1800000'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $file = $validated['audio'];
        $asset = $this->assetService->storeUploadedFile(
            user: $user,
            file: $file,
            kind: AssetKind::Audio,
            project: $project,
            durationMs: isset($validated['duration_ms']) ? (int) $validated['duration_ms'] : null,
        );

        $settings = $project->render_settings ?? [];
        $settings['visualizer_audio_asset_uuid'] = $asset->uuid;
        $settings['visualizer_audio_name'] = Str::limit($file->getClientOriginalName(), 120, '');
        if ($asset->duration_ms !== null) {
            $settings['visualizer_audio_duration_ms'] = $asset->duration_ms;
        }

        $project->forceFill(['render_settings' => $settings])->save();

        return response()->json([
            'asset_uuid' => $asset->uuid,
            'name' => $settings['visualizer_audio_name'],
            'url' => $this->assetService->signedUrl($asset),
            'duration_ms' => $asset->duration_ms,
        ], 201);
    }

    public function selectAudio(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        if ($project->type !== ProjectType::Visualizer) {
            abort(404);
        }

        /** @var array{asset_uuid: string, name?: string|null} $validated */
        $validated = $request->validate([
            'asset_uuid' => ['required', 'string', 'max:64'],
            'name' => ['nullable', 'string', 'max:140'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $asset = Asset::query()
            ->where('uuid', $validated['asset_uuid'])
            ->where('user_id', $user->id)
            ->first();

        if ($asset === null || ! in_array($asset->kind, [AssetKind::Audio, AssetKind::Bgm], true)) {
            return response()->json(['message' => 'File audio tidak ditemukan atau bukan milik Anda.'], 404);
        }

        if ($asset->isArchivedToDrive()) {
            try {
                $restored = $this->driveArchive->restoreAssetFromDrive($asset);
                if (! $restored) {
                    return response()->json(['message' => 'Gagal memulihkan audio dari Google Drive.'], 422);
                }
                $asset->refresh();
            } catch (\Throwable $e) {
                return response()->json(['message' => 'Gagal memulihkan audio dari Google Drive: '.$e->getMessage()], 422);
            }
        }

        $displayName = trim((string) ($validated['name'] ?? ''));
        if ($displayName === '') {
            $displayName = $this->filenameResolver->resolveFilename($asset);
        }

        $settings = $project->render_settings ?? [];
        $settings['visualizer_audio_asset_uuid'] = $asset->uuid;
        $settings['visualizer_audio_name'] = Str::limit($displayName, 140, '');
        if ($asset->duration_ms !== null) {
            $settings['visualizer_audio_duration_ms'] = $asset->duration_ms;
        }

        $project->forceFill(['render_settings' => $settings])->save();

        return response()->json([
            'asset_uuid' => $asset->uuid,
            'name' => $settings['visualizer_audio_name'],
            'url' => $this->assetService->signedUrl($asset),
            'duration_ms' => $asset->duration_ms,
        ]);
    }

    public function uploadMedia(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        if ($project->type !== ProjectType::Visualizer) {
            abort(404);
        }

        /** @var array{file: \Illuminate\Http\UploadedFile} $validated */
        $validated = $request->validate([
            'file' => ['required', 'file', 'max:102400'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $file = $validated['file'];
        $mime = (string) ($file->getMimeType() ?: $file->getClientMimeType());
        $kind = str_starts_with($mime, 'video/') ? AssetKind::Video : AssetKind::Image;

        $asset = $this->assetService->storeUploadedFile(
            user: $user,
            file: $file,
            kind: $kind,
            project: $project,
        );

        return response()->json([
            'asset_uuid' => $asset->uuid,
            'name' => Str::limit($file->getClientOriginalName(), 120, ''),
            'is_video' => $kind === AssetKind::Video,
            'url' => $this->assetService->signedUrl($asset),
        ], 201);
    }

    public function uploadLogo(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        if ($project->type !== ProjectType::Visualizer) {
            abort(404);
        }

        /** @var array{logo: \Illuminate\Http\UploadedFile} $validated */
        $validated = $request->validate([
            'logo' => ['required', 'file', 'max:5120'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $asset = $this->assetService->storeUploadedFile(
            user: $user,
            file: $validated['logo'],
            kind: AssetKind::Ref,
            project: $project,
        );

        $settings = $project->render_settings ?? [];
        $settings['visualizer_logo_asset_uuid'] = $asset->uuid;
        $project->forceFill(['render_settings' => $settings])->save();

        return response()->json([
            'asset_uuid' => $asset->uuid,
            'url' => $this->assetService->signedUrl($asset),
        ], 201);
    }

    public function syncLyrics(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        if ($project->type !== ProjectType::Visualizer) {
            abort(404);
        }

        /** @var array{audio_base64: string, mode: string, language?: string|null, lines?: list<string>|null} $validated */
        $validated = $request->validate([
            'audio_base64' => ['required', 'string', 'max:20000000'],
            'mode' => ['required', Rule::in(['align', 'tr'])],
            'language' => ['nullable', 'string', 'max:40'],
            'lines' => ['nullable', 'array', 'max:500'],
            'lines.*' => ['string', 'max:400'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $lines = array_map('strval', $validated['lines'] ?? []);

        if ($validated['mode'] === 'align' && $lines === []) {
            return response()->json(['message' => 'Isi lirik dulu sebelum menyelaraskan dengan Gemini.'], 422);
        }

        $items = $this->syncService->syncWithGemini(
            user: $user,
            wavBase64: $validated['audio_base64'],
            mode: $validated['mode'],
            language: $validated['language'] ?? null,
            lines: $lines,
        );

        return response()->json(['items' => $items]);
    }

    public function quranSurahs(): JsonResponse
    {
        try {
            return response()->json([
                'surahs' => $this->quranService->listSurahs(),
            ]);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }
    }

    public function quranAyahs(Request $request): JsonResponse
    {
        /** @var array{surah: int, from: int, to: int, lang?: string|null} $validated */
        $validated = $request->validate([
            'surah' => ['required', 'integer', 'min:1', 'max:114'],
            'from' => ['required', 'integer', 'min:1', 'max:286'],
            'to' => ['required', 'integer', 'min:1', 'max:286'],
            'lang' => ['nullable', Rule::in(['id', 'en'])],
        ]);

        try {
            $payload = $this->quranService->fetchAyahRange(
                surah: (int) $validated['surah'],
                from: (int) $validated['from'],
                to: (int) $validated['to'],
                lang: (string) ($validated['lang'] ?? 'id'),
            );

            return response()->json($payload);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
