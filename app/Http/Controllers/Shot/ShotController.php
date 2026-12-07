<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shot;

use App\Enums\ApiKeyProvider;
use App\Enums\AssetKind;
use App\Enums\GenerationJobStatus;
use App\Enums\GenerationJobType;
use App\Exceptions\ProviderKeyException;
use App\Http\Controllers\Controller;
use App\Jobs\GenerateImageJob;
use App\Models\GenerationJob;
use App\Models\Shot;
use App\Models\User;
use App\Services\Batch\BatchService;
use App\Services\Keys\KeyPool;
use App\Services\Studio\AssetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class ShotController extends Controller
{
    public function __construct(
        private readonly KeyPool $keyPool,
        private readonly AssetService $assetService,
        private readonly BatchService $batchService,
    ) {
    }

    public function update(Request $request, Shot $shot): JsonResponse
    {
        Gate::authorize('update', $shot);

        /** @var array<string, mixed> $validated */
        $validated = $request->validate([
            'title' => ['sometimes', 'string', 'max:200'],
            'image_prompt' => ['sometimes', 'string', 'max:3000'],
            'image_prompt_en' => ['sometimes', 'nullable', 'string', 'max:3000'],
            'video_prompt' => ['sometimes', 'nullable', 'string', 'max:3000'],
            'camera_effect' => ['sometimes', 'string', 'max:40'],
            'overlay_effect' => ['sometimes', 'string', 'max:40'],
        ]);

        if (isset($validated['image_prompt']) && $validated['image_prompt'] !== $shot->image_prompt && ! isset($validated['image_prompt_en'])) {
            $validated['image_prompt_en'] = null;
        }

        $shot->fill($validated)->save();

        return response()->json(['shot' => $shot->fresh()]);
    }

    public function generateImage(Request $request, Shot $shot): JsonResponse
    {
        Gate::authorize('update', $shot);

        /** @var array{route?: string, aspect?: string} $validated */
        $validated = $request->validate([
            'route' => ['nullable', Rule::in(['cloudflare', 'pro'])],
            'aspect' => ['nullable', Rule::in(['16:9', '9:16', '1:1', '4:5', '4:3'])],
        ]);

        /** @var User $user */
        $user = $request->user();
        $route = $validated['route'] ?? 'cloudflare';
        $aspect = $validated['aspect'] ?? $shot->scene->project->aspect_ratio;

        if ($route === 'cloudflare' && $this->keyPool->acquire($user, ApiKeyProvider::Cloudflare) === null) {
            throw new ProviderKeyException('Pasang API key Cloudflare Workers AI terlebih dahulu.', 'NO_VALID_KEY');
        }

        $job = GenerationJob::query()->create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $shot->scene->project_id,
            'user_id' => $user->id,
            'type' => GenerationJobType::Image,
            'target_type' => 'shot',
            'target_id' => $shot->id,
            'provider' => $route,
            'model_slug' => $route === 'cloudflare' ? 'flux-1-schnell-cf' : 'z-image-pro',
            'payload' => [
                'shot_id' => $shot->id,
                'aspect' => $aspect,
                'route' => $route,
            ],
            'status' => GenerationJobStatus::Queued,
            'idempotency_key' => sha1("shot_img|{$user->id}|{$shot->id}|{$aspect}|".now()->format('YmdHis')),
        ]);

        GenerateImageJob::dispatch($job->id);

        return response()->json(['job' => $job], 202);
    }

    public function upload(Request $request, Shot $shot): JsonResponse
    {
        Gate::authorize('update', $shot);

        /** @var array{file: \Illuminate\Http\UploadedFile} $validated */
        $validated = $request->validate([
            'file' => ['required', 'file', 'max:102400'],
        ]);

        $file = $validated['file'];
        $mime = (string) ($file->getMimeType() ?: $file->getClientMimeType());
        $isVideo = str_starts_with($mime, 'video/');
        $kind = $isVideo ? AssetKind::Video : AssetKind::Image;

        /** @var User $user */
        $user = $request->user();
        $project = $shot->scene->project;
        $asset = $this->assetService->storeUploadedFile($user, $file, $kind, $project);

        if ($isVideo) {
            $shot->forceFill([
                'video_asset_id' => $asset->id,
                'video_status' => 'ready',
                'last_error' => null,
            ])->save();
        } else {
            $shot->forceFill([
                'user_asset_id' => $asset->id,
                'image_status' => 'ready',
                'last_error' => null,
            ])->save();
        }

        $this->batchService->recalculateProjectProgress($project);

        return response()->json([
            'asset_uuid' => $asset->uuid,
            'url' => $this->assetService->signedUrl($asset),
            'is_video' => $isVideo,
        ], 201);
    }
}
