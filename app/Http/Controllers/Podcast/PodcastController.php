<?php

declare(strict_types=1);

namespace App\Http\Controllers\Podcast;

use App\Enums\ApiKeyProvider;
use App\Enums\AssetKind;
use App\Enums\AssetSource;
use App\Enums\ProjectType;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\Project;
use App\Models\User;
use App\Models\UserApiKey;
use App\Models\Voice;
use App\Providers\Ai\Contracts\ImageProvider;
use App\Services\Keys\KeyPool;
use App\Services\Podcast\PodcastStudioService;
use App\Services\Render\RenderQuotaService;
use App\Services\Studio\ArabicTashkeelService;
use App\Services\Studio\AssetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class PodcastController extends Controller
{
    public function __construct(
        private readonly PodcastStudioService $podcastService,
        private readonly AssetService $assetService,
        private readonly RenderQuotaService $renderQuotaService,
    ) {
    }

    public function show(Request $request, Project $project): Response
    {
        Gate::authorize('view', $project);

        if ($project->type !== ProjectType::Podcast) {
            abort(404);
        }

        /** @var User $user */
        $user = $request->user();

        $audioUrl = null;
        $audioDurationMs = (int) ($project->render_settings['podcast_audio_duration_ms'] ?? 0);
        $assetId = $project->render_settings['podcast_audio_asset_id'] ?? null;

        if (is_numeric($assetId)) {
            $asset = Asset::query()->whereKey((int) $assetId)->where('user_id', $project->user_id)->first();
            if ($asset !== null) {
                $audioUrl = $this->assetService->signedUrl($asset);
                $audioDurationMs = (int) ($asset->duration_ms ?? $audioDurationMs);
            }
        }

        $rawState = is_array($project->render_settings['podcast_state'] ?? null)
            ? $project->render_settings['podcast_state']
            : [];

        return Inertia::render('Podcast/Studio', [
            'project' => $project,
            'podcast_state' => $this->hydrateStateUrls(PodcastStudioService::defaultState($rawState), $user),
            'audio_url' => $audioUrl,
            'audio_duration_ms' => $audioDurationMs,
            'free_renders_left' => $this->renderQuotaService->remainingFreeToday($user),
        ]);
    }

    public function generateScript(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        if ($project->type !== ProjectType::Podcast) {
            abort(404);
        }

        $maxDuration = (int) config('studio.voice.max_duration_minutes', 15);

        /** @var array{idea: string, duration_minutes: float, language_code?: string|null, podcast_style?: string|null, host_name?: string|null, guest_name?: string|null, tone?: string|null} $validated */
        $validated = $request->validate([
            'idea' => ['required', 'string', 'min:3', 'max:1000'],
            'duration_minutes' => ['required', 'numeric', 'min:0.5', "max:{$maxDuration}"],
            'language_code' => ['nullable', 'string', 'max:8'],
            'podcast_style' => ['nullable', Rule::in(['ngobrol_santai', 'tanya_jawab', 'debat_seru', 'kajian_islami', 'storytelling_duo'])],
            'host_name' => ['nullable', 'string', 'max:40'],
            'guest_name' => ['nullable', 'string', 'max:40'],
            'tone' => ['nullable', 'string', 'max:150'],
        ]);

        if (! empty($validated['language_code'])) {
            $project->forceFill(['language_code' => $validated['language_code']])->save();
        }

        /** @var User $user */
        $user = $request->user();
        $job = $this->podcastService->enqueueScript($user, $project, [
            'idea' => $validated['idea'],
            'duration_minutes' => (float) $validated['duration_minutes'],
            'podcast_style' => $validated['podcast_style'] ?? 'ngobrol_santai',
            'host_name' => trim((string) ($validated['host_name'] ?? '')) ?: 'Dimas',
            'guest_name' => trim((string) ($validated['guest_name'] ?? '')) ?: 'Nadia',
            'tone' => $validated['tone'] ?? '',
        ]);

        return response()->json(['job' => $job], 202);
    }

    public function generateAudio(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        if ($project->type !== ProjectType::Podcast) {
            abort(404);
        }

        /** @var array{turns: list<array<string, mixed>>, host_voice_id: int, guest_voice_id: int, host_name?: string|null, guest_name?: string|null} $validated */
        $validated = $request->validate([
            'turns' => ['required', 'array', 'min:1', 'max:60'],
            'turns.*.speaker' => ['required', Rule::in(['host', 'guest'])],
            'turns.*.emotion' => ['nullable', 'string', 'max:24'],
            'turns.*.camera_angle' => ['nullable', 'string', 'max:40'],
            'turns.*.image_prompt' => ['nullable', 'string', 'max:2000'],
            'turns.*.flow_prompt' => ['nullable', 'string', 'max:2000'],
            'turns.*.image_asset_uuid' => ['nullable', 'string', 'max:64'],
            'turns.*.video_asset_uuid' => ['nullable', 'string', 'max:64'],
            'turns.*.text' => ['required', 'string', 'min:2', 'max:1500'],
            'host_voice_id' => ['required', 'integer', 'exists:voices,id'],
            'guest_voice_id' => ['required', 'integer', 'exists:voices,id'],
            'host_name' => ['nullable', 'string', 'max:40'],
            'guest_name' => ['nullable', 'string', 'max:40'],
        ]);

        $hostVoice = Voice::query()->findOrFail((int) $validated['host_voice_id']);
        $guestVoice = Voice::query()->findOrFail((int) $validated['guest_voice_id']);

        $existingState = is_array($project->render_settings['podcast_state'] ?? null)
            ? $project->render_settings['podcast_state']
            : [];
        $existingTurns = is_array($existingState['turns'] ?? null) ? $existingState['turns'] : [];

        $normalizedTurns = [];
        foreach ($validated['turns'] as $idx => $t) {
            $prev = is_array($existingTurns[$idx] ?? null) ? $existingTurns[$idx] : [];
            $normalizedTurns[] = [
                'speaker' => $t['speaker'],
                'emotion' => trim((string) ($t['emotion'] ?? 'santai')) ?: 'santai',
                'camera_angle' => trim((string) ($t['camera_angle'] ?? $prev['camera_angle'] ?? '')) ?: ($t['speaker'] === 'host' ? 'mcu_host' : 'mcu_guest'),
                'image_prompt' => trim((string) ($t['image_prompt'] ?? $prev['image_prompt'] ?? '')),
                'flow_prompt' => trim((string) ($t['flow_prompt'] ?? $prev['flow_prompt'] ?? '')),
                'image_asset_uuid' => $t['image_asset_uuid'] ?? ($prev['image_asset_uuid'] ?? null),
                'video_asset_uuid' => $t['video_asset_uuid'] ?? ($prev['video_asset_uuid'] ?? null),
                'text' => ArabicTashkeelService::formatMultilingualLines(trim((string) $t['text'])),
            ];
        }

        $nextState = PodcastStudioService::defaultState(array_merge($existingState, [
            'host_name' => trim((string) ($validated['host_name'] ?? '')) ?: ($existingState['host_name'] ?? 'Dimas'),
            'guest_name' => trim((string) ($validated['guest_name'] ?? '')) ?: ($existingState['guest_name'] ?? 'Nadia'),
            'host_voice_id' => $hostVoice->id,
            'guest_voice_id' => $guestVoice->id,
            'turns' => PodcastStudioService::estimateTurnTimings($normalizedTurns),
        ]));

        $project->forceFill([
            'render_settings' => array_merge($project->render_settings ?? [], [
                'podcast_state' => $nextState,
            ]),
        ])->save();

        /** @var User $user */
        $user = $request->user();
        $job = $this->podcastService->enqueueAudio(
            user: $user,
            project: $project,
            turns: $normalizedTurns,
            hostVoice: $hostVoice,
            guestVoice: $guestVoice,
        );

        return response()->json(['job' => $job], 202);
    }

    public function saveState(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        if ($project->type !== ProjectType::Podcast) {
            abort(404);
        }

        /** @var array{title?: string|null, aspect_ratio?: string|null, state: array<string, mixed>} $validated */
        $validated = $request->validate([
            'title' => ['nullable', 'string', 'max:200'],
            'aspect_ratio' => ['nullable', Rule::in(['16:9', '9:16'])],
            'state' => ['required', 'array'],
        ]);

        $incomingState = $validated['state'];
        unset($incomingState['host_ref_url'], $incomingState['guest_ref_url'], $incomingState['studio_ref_url']);

        if (isset($incomingState['turns']) && is_array($incomingState['turns'])) {
            $cleanTurns = [];
            foreach ($incomingState['turns'] as $turn) {
                if (! is_array($turn) || trim((string) ($turn['text'] ?? '')) === '') {
                    continue;
                }
                $speaker = ($turn['speaker'] ?? 'host') === 'guest' ? 'guest' : 'host';
                $cleanTurns[] = [
                    'speaker' => $speaker,
                    'emotion' => trim((string) ($turn['emotion'] ?? 'santai')) ?: 'santai',
                    'camera_angle' => trim((string) ($turn['camera_angle'] ?? '')) ?: ($speaker === 'host' ? 'mcu_host' : 'mcu_guest'),
                    'image_prompt' => trim((string) ($turn['image_prompt'] ?? '')),
                    'flow_prompt' => trim((string) ($turn['flow_prompt'] ?? '')),
                    'image_asset_uuid' => ! empty($turn['image_asset_uuid']) ? (string) $turn['image_asset_uuid'] : null,
                    'video_asset_uuid' => ! empty($turn['video_asset_uuid']) ? (string) $turn['video_asset_uuid'] : null,
                    'text' => ArabicTashkeelService::formatMultilingualLines(trim((string) $turn['text'])),
                    'start_ms' => max(0, (int) ($turn['start_ms'] ?? 0)),
                    'end_ms' => max(100, (int) ($turn['end_ms'] ?? 1500)),
                ];
            }
            $incomingState['turns'] = $cleanTurns;
        }

        $nextState = PodcastStudioService::defaultState($incomingState);
        $nextTitle = trim((string) ($validated['title'] ?? '')) ?: $project->title;

        $project->forceFill([
            'title' => $nextTitle,
            'aspect_ratio' => $validated['aspect_ratio'] ?? $project->aspect_ratio,
            'render_settings' => array_merge($project->render_settings ?? [], [
                'podcast_state' => $nextState,
            ]),
        ])->save();

        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'message' => 'Pengaturan Podcast Studio tersimpan.',
            'title' => $nextTitle,
            'podcast_state' => $this->hydrateStateUrls($nextState, $user),
        ]);
    }

    public function generateTurnImage(
        Request $request,
        Project $project,
        int $index,
        KeyPool $keyPool,
        ImageProvider $imageProvider,
    ): JsonResponse {
        Gate::authorize('update', $project);

        if ($project->type !== ProjectType::Podcast) {
            abort(404);
        }

        /** @var User $user */
        $user = $request->user();
        $state = PodcastStudioService::defaultState(
            is_array($project->render_settings['podcast_state'] ?? null) ? $project->render_settings['podcast_state'] : []
        );

        if (! isset($state['turns'][$index]) || ! is_array($state['turns'][$index])) {
            abort(404, 'Giliran dialog tidak ditemukan.');
        }

        $turn = $state['turns'][$index];
        $prompt = trim((string) ($request->input('prompt') ?? $turn['image_prompt'] ?? ''));
        $speaker = ($turn['speaker'] ?? 'host') === 'guest' ? 'guest' : 'host';
        $cameraAngle = (string) ($turn['camera_angle'] ?? 'mcu_host');
        if ($prompt === '') {
            $lock = PodcastStudioService::buildLockPrefix($state, $speaker, $cameraAngle);
            $prompt = trim("{$lock} Cinematic podcast shot ({$cameraAngle}), natural expression, realistic lighting.");
        }

        $aspect = $project->aspect_ratio === '9:16' ? '9:16' : '16:9';

        $imageResult = $keyPool->runWithRotation(
            $user,
            ApiKeyProvider::Cloudflare,
            fn (UserApiKey $key) => $imageProvider->generate($prompt, $aspect, null, $key),
        );

        $asset = $this->assetService->storeBytes(
            user: $user,
            bytes: $imageResult->bytes,
            kind: AssetKind::Image,
            source: AssetSource::Cloudflare,
            mime: $imageResult->mime,
            extension: $imageResult->extension,
            project: $project,
            width: $imageResult->width,
            height: $imageResult->height,
        );

        $state['turns'][$index]['image_asset_uuid'] = $asset->uuid;
        $state['turns'][$index]['image_prompt'] = $prompt;

        $project->forceFill([
            'render_settings' => array_merge($project->render_settings ?? [], [
                'podcast_state' => $state,
            ]),
        ])->save();

        return response()->json([
            'asset_uuid' => $asset->uuid,
            'image_url' => $this->assetService->signedUrl($asset),
            'image_prompt' => $prompt,
        ], 201);
    }

    public function uploadTurnMedia(Request $request, Project $project, int $index): JsonResponse
    {
        Gate::authorize('update', $project);

        if ($project->type !== ProjectType::Podcast) {
            abort(404);
        }

        /** @var array{file: \Illuminate\Http\UploadedFile} $validated */
        $validated = $request->validate([
            'file' => ['required', 'file', 'max:102400'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $state = PodcastStudioService::defaultState(
            is_array($project->render_settings['podcast_state'] ?? null) ? $project->render_settings['podcast_state'] : []
        );

        if (! isset($state['turns'][$index]) || ! is_array($state['turns'][$index])) {
            abort(404, 'Giliran dialog tidak ditemukan.');
        }

        $file = $validated['file'];
        $mime = (string) ($file->getMimeType() ?: $file->getClientMimeType());
        $isVideo = str_starts_with($mime, 'video/');
        $kind = $isVideo ? AssetKind::Video : AssetKind::Image;

        $asset = $this->assetService->storeUploadedFile(
            user: $user,
            file: $file,
            kind: $kind,
            project: $project,
        );

        if ($isVideo) {
            $state['turns'][$index]['video_asset_uuid'] = $asset->uuid;
        } else {
            $state['turns'][$index]['image_asset_uuid'] = $asset->uuid;
        }

        $project->forceFill([
            'render_settings' => array_merge($project->render_settings ?? [], [
                'podcast_state' => $state,
            ]),
        ])->save();

        return response()->json([
            'asset_uuid' => $asset->uuid,
            'is_video' => $isVideo,
            'url' => $this->assetService->signedUrl($asset),
            'name' => Str::limit($file->getClientOriginalName(), 120, ''),
        ], 201);
    }

    public function handleMasterRef(
        Request $request,
        Project $project,
        KeyPool $keyPool,
        ImageProvider $imageProvider,
    ): JsonResponse {
        Gate::authorize('update', $project);

        if ($project->type !== ProjectType::Podcast) {
            abort(404);
        }

        /** @var array{role: string, mode?: string|null, file?: \Illuminate\Http\UploadedFile|null} $validated */
        $validated = $request->validate([
            'role' => ['required', Rule::in(['host', 'guest', 'studio'])],
            'mode' => ['nullable', Rule::in(['upload', 'generate', 'clear'])],
            'file' => ['nullable', 'file', 'image', 'max:10240'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $state = PodcastStudioService::defaultState(
            is_array($project->render_settings['podcast_state'] ?? null) ? $project->render_settings['podcast_state'] : []
        );

        $role = $validated['role'];
        $mode = $validated['mode'] ?? ($request->hasFile('file') ? 'upload' : 'generate');
        $field = "{$role}_ref_asset_uuid";

        if ($mode === 'clear') {
            $state[$field] = null;
            $project->forceFill([
                'render_settings' => array_merge($project->render_settings ?? [], ['podcast_state' => $state]),
            ])->save();

            return response()->json(['asset_uuid' => null, 'url' => null]);
        }

        if ($mode === 'upload') {
            $file = $request->file('file');
            if ($file === null) {
                abort(422, 'File foto referensi wajib dipilih.');
            }
            $asset = $this->assetService->storeUploadedFile(
                user: $user,
                file: $file,
                kind: AssetKind::Ref,
                project: $project,
            );
        } else {
            $dnaKey = "{$role}_dna";
            $dna = trim((string) ($request->input('dna') ?? $state[$dnaKey] ?? ''));
            $studioDna = trim((string) ($state['studio_dna'] ?? ''));
            $prompt = match ($role) {
                'studio' => "Empty cinematic podcast studio set establishing shot, {$studioDna}, crisp architectural detail, photorealistic lighting, no people.",
                'guest' => "Medium portrait reference shot of podcast guest on right chair, {$dna}, in {$studioDna}, facing slightly left toward camera, consistent face and outfit, photorealistic.",
                default => "Medium portrait reference shot of podcast host on left chair, {$dna}, in {$studioDna}, facing slightly right toward camera, consistent face and outfit, photorealistic.",
            };
            $aspect = $project->aspect_ratio === '9:16' ? '9:16' : '16:9';
            $imageResult = $keyPool->runWithRotation(
                $user,
                ApiKeyProvider::Cloudflare,
                fn (UserApiKey $key) => $imageProvider->generate($prompt, $aspect, null, $key),
            );
            $asset = $this->assetService->storeBytes(
                user: $user,
                bytes: $imageResult->bytes,
                kind: AssetKind::Ref,
                source: AssetSource::Cloudflare,
                mime: $imageResult->mime,
                extension: $imageResult->extension,
                project: $project,
                width: $imageResult->width,
                height: $imageResult->height,
            );
        }

        $state[$field] = $asset->uuid;
        $project->forceFill([
            'render_settings' => array_merge($project->render_settings ?? [], ['podcast_state' => $state]),
        ])->save();

        return response()->json([
            'asset_uuid' => $asset->uuid,
            'url' => $this->assetService->signedUrl($asset),
        ], 201);
    }

    public function flowPacket(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('view', $project);

        if ($project->type !== ProjectType::Podcast) {
            abort(404);
        }

        /** @var User $user */
        $user = $request->user();
        $rawState = is_array($project->render_settings['podcast_state'] ?? null)
            ? $project->render_settings['podcast_state']
            : [];
        $state = $this->hydrateStateUrls(PodcastStudioService::defaultState($rawState), $user);

        $shots = [];
        foreach ($state['turns'] as $idx => $turn) {
            $num = $idx + 1;
            $pad = str_pad((string) $num, 2, '0', STR_PAD_LEFT);
            $speaker = ($turn['speaker'] ?? 'host') === 'guest' ? 'guest' : 'host';
            $speakerName = $speaker === 'guest' ? ($state['guest_name'] ?: 'Tamu') : ($state['host_name'] ?: 'Host');
            $angle = (string) ($turn['camera_angle'] ?? 'mcu_host');
            $lock = PodcastStudioService::buildLockPrefix($state, $speaker, $angle);
            $flowPrompt = trim((string) ($turn['flow_prompt'] ?? ''));
            if ($flowPrompt === '') {
                $flowPrompt = trim("{$lock} Cinematic podcast shot ({$angle}). {$speakerName} speaks naturally with authentic lip movement and subtle hand gestures, {$turn['emotion']} mood. Keep face, outfit, and studio lighting identical.");
            }

            $shots[] = [
                'index' => $num,
                'filename' => "shot_{$pad}_{$speaker}.mp4",
                'image_filename' => "shot_{$pad}_{$speaker}.png",
                'speaker' => $speaker,
                'speaker_name' => $speakerName,
                'emotion' => $turn['emotion'] ?? 'santai',
                'camera_angle' => $angle,
                'duration_ms' => max(1000, (int) ($turn['end_ms'] ?? 2000) - (int) ($turn['start_ms'] ?? 0)),
                'start_ms' => (int) ($turn['start_ms'] ?? 0),
                'end_ms' => (int) ($turn['end_ms'] ?? 2000),
                'image_url' => $turn['image_url'] ?? null,
                'video_url' => $turn['video_url'] ?? null,
                'flow_prompt' => $flowPrompt,
                'text' => (string) ($turn['text'] ?? ''),
            ];
        }

        return response()->json([
            'schema_version' => 1,
            'project_uuid' => $project->uuid,
            'title' => $project->title,
            'aspect_ratio' => $project->aspect_ratio,
            'studio_origin' => $request->getSchemeAndHttpHost(),
            'character_lock' => [
                'host' => $state['host_dna'] ?? '',
                'guest' => $state['guest_dna'] ?? '',
                'studio' => $state['studio_dna'] ?? '',
            ],
            'master_images' => [
                'host_ref_url' => $state['host_ref_url'] ?? null,
                'guest_ref_url' => $state['guest_ref_url'] ?? null,
                'studio_ref_url' => $state['studio_ref_url'] ?? null,
            ],
            'shots' => $shots,
        ]);
    }

    /**
     * Hydrate signed URLs for master references and per-turn images/videos without mutating persisted state.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    private function hydrateStateUrls(array $state, User $user): array
    {
        $uuids = [];
        foreach (['host_ref_asset_uuid', 'guest_ref_asset_uuid', 'studio_ref_asset_uuid'] as $refKey) {
            if (! empty($state[$refKey])) {
                $uuids[] = (string) $state[$refKey];
            }
        }
        foreach ($state['turns'] as $t) {
            if (! is_array($t)) {
                continue;
            }
            if (! empty($t['image_asset_uuid'])) {
                $uuids[] = (string) $t['image_asset_uuid'];
            }
            if (! empty($t['video_asset_uuid'])) {
                $uuids[] = (string) $t['video_asset_uuid'];
            }
        }

        $assetMap = $uuids !== []
            ? Asset::query()
                ->whereIn('uuid', array_values(array_unique($uuids)))
                ->where('user_id', $user->id)
                ->get()
                ->keyBy('uuid')
            : collect();

        $resolve = function (?string $uuid) use ($assetMap): ?string {
            if ($uuid === null || $uuid === '') {
                return null;
            }
            $asset = $assetMap->get($uuid);

            return $asset instanceof Asset ? $this->assetService->signedUrl($asset) : null;
        };

        $state['host_ref_url'] = $resolve(isset($state['host_ref_asset_uuid']) ? (string) $state['host_ref_asset_uuid'] : null);
        $state['guest_ref_url'] = $resolve(isset($state['guest_ref_asset_uuid']) ? (string) $state['guest_ref_asset_uuid'] : null);
        $state['studio_ref_url'] = $resolve(isset($state['studio_ref_asset_uuid']) ? (string) $state['studio_ref_asset_uuid'] : null);

        $hydratedTurns = [];
        foreach ($state['turns'] as $t) {
            if (! is_array($t)) {
                continue;
            }
            $t['image_url'] = $resolve(isset($t['image_asset_uuid']) ? (string) $t['image_asset_uuid'] : null);
            $t['video_url'] = $resolve(isset($t['video_asset_uuid']) ? (string) $t['video_asset_uuid'] : null);
            $hydratedTurns[] = $t;
        }
        $state['turns'] = $hydratedTurns;

        return $state;
    }
}
