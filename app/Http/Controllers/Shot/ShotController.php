<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shot;

use App\Enums\AiModelKind;
use App\Enums\ApiKeyProvider;
use App\Enums\AssetKind;
use App\Enums\CreditReason;
use App\Enums\GenerationJobStatus;
use App\Enums\GenerationJobType;
use App\Exceptions\ProviderKeyException;
use App\Http\Controllers\Controller;
use App\Jobs\GenerateImageJob;
use App\Jobs\GenerateProImageJob;
use App\Jobs\GenerateVideoJob;
use App\Models\AiModel;
use App\Models\GenerationJob;
use App\Models\Shot;
use App\Models\User;
use App\Services\Batch\BatchService;
use App\Services\Credits\CreditService;
use App\Services\Keys\KeyPool;
use App\Services\Studio\AssetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class ShotController extends Controller
{
    public function __construct(
        private readonly KeyPool $keyPool,
        private readonly AssetService $assetService,
        private readonly BatchService $batchService,
        private readonly CreditService $creditService,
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

        if ($route === 'pro') {
            $cost = (int) config('studio.credits.image_pro_cost', 1);
            $idempotencyKey = sha1("pro_img|{$user->id}|{$shot->id}|{$shot->image_prompt}|z-image-pro|".now()->format('YmdHi'));

            $existing = GenerationJob::query()
                ->where('idempotency_key', $idempotencyKey)
                ->orWhere(function ($q) use ($user, $shot): void {
                    $q->where('user_id', $user->id)
                        ->where('target_type', 'shot')
                        ->where('target_id', $shot->id)
                        ->where('model_slug', 'z-image-pro')
                        ->whereIn('status', [GenerationJobStatus::Queued->value, GenerationJobStatus::Running->value]);
                })
                ->first();
            if ($existing !== null) {
                return response()->json(['job' => $existing], 202);
            }

            $job = DB::transaction(function () use ($user, $shot, $aspect, $cost, $idempotencyKey): GenerationJob {
                $ledger = $this->creditService->charge(
                    user: $user,
                    amount: $cost,
                    reason: CreditReason::ImagePro,
                    idempotencyKey: "charge:{$idempotencyKey}",
                    refType: 'shot',
                    refId: $shot->id,
                    note: "Gambar Pro shot #{$shot->position}",
                );

                return GenerationJob::query()->create([
                    'uuid' => (string) Str::uuid(),
                    'project_id' => $shot->scene->project_id,
                    'user_id' => $user->id,
                    'type' => GenerationJobType::Image,
                    'target_type' => 'shot',
                    'target_id' => $shot->id,
                    'provider' => 'kie',
                    'model_slug' => 'z-image-pro',
                    'payload' => [
                        'shot_id' => $shot->id,
                        'aspect' => $aspect,
                        'route' => 'pro',
                    ],
                    'status' => GenerationJobStatus::Queued,
                    'idempotency_key' => $idempotencyKey,
                    'credit_cost' => $cost,
                    'credit_ledger_id' => $ledger->id,
                ]);
            });

            GenerateProImageJob::dispatch($job->id);

            return response()->json(['job' => $job], 202);
        }

        if ($this->keyPool->acquire($user, ApiKeyProvider::Cloudflare) === null) {
            throw new ProviderKeyException('Pasang API key Cloudflare Workers AI terlebih dahulu.', 'NO_VALID_KEY');
        }

        $job = GenerationJob::query()->create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $shot->scene->project_id,
            'user_id' => $user->id,
            'type' => GenerationJobType::Image,
            'target_type' => 'shot',
            'target_id' => $shot->id,
            'provider' => 'cloudflare',
            'model_slug' => 'flux-1-schnell-cf',
            'payload' => [
                'shot_id' => $shot->id,
                'aspect' => $aspect,
                'route' => 'cloudflare',
            ],
            'status' => GenerationJobStatus::Queued,
            'idempotency_key' => sha1("shot_img|{$user->id}|{$shot->id}|{$aspect}|".now()->format('YmdHis')),
        ]);

        GenerateImageJob::dispatch($job->id);

        return response()->json(['job' => $job], 202);
    }

    public function generateVideo(Request $request, Shot $shot): JsonResponse
    {
        Gate::authorize('update', $shot);

        /** @var array{model_slug: string, video_prompt?: string|null, aspect?: string, duration?: int} $validated */
        $validated = $request->validate([
            'model_slug' => ['required', 'string', 'max:60'],
            'video_prompt' => ['nullable', 'string', 'max:3000'],
            'aspect' => ['nullable', Rule::in(['16:9', '9:16'])],
            'duration' => ['nullable', 'integer', Rule::in([5])],
        ]);

        $model = AiModel::query()
            ->where('slug', $validated['model_slug'])
            ->where('kind', AiModelKind::Video)
            ->where('is_active', true)
            ->firstOrFail();

        /** @var User $user */
        $user = $request->user();
        $prompt = trim((string) ($validated['video_prompt'] ?? $shot->video_prompt ?? $shot->image_prompt));
        $aspect = $validated['aspect'] ?? ($shot->scene->project->aspect_ratio === '9:16' ? '9:16' : '16:9');
        $duration = (int) ($validated['duration'] ?? 5);

        $idempotencyKey = sha1("video_ai|{$user->id}|{$shot->id}|{$prompt}|{$model->slug}|".now()->format('YmdHi'));
        $existing = GenerationJob::query()->where('idempotency_key', $idempotencyKey)->first();
        if ($existing !== null) {
            return response()->json(['job' => $existing], 202);
        }

        $job = DB::transaction(function () use ($user, $shot, $model, $prompt, $aspect, $duration, $idempotencyKey): GenerationJob {
            $ledger = $this->creditService->charge(
                user: $user,
                amount: $model->credit_cost,
                reason: CreditReason::VideoAi,
                idempotencyKey: "charge:{$idempotencyKey}",
                refType: 'shot',
                refId: $shot->id,
                note: "Image-to-Video ({$model->label}) shot #{$shot->position}",
            );

            $shot->forceFill(['video_prompt' => $prompt])->save();

            return GenerationJob::query()->create([
                'uuid' => (string) Str::uuid(),
                'project_id' => $shot->scene->project_id,
                'user_id' => $user->id,
                'type' => GenerationJobType::Video,
                'target_type' => 'shot',
                'target_id' => $shot->id,
                'provider' => $model->provider,
                'model_slug' => $model->slug,
                'payload' => [
                    'shot_id' => $shot->id,
                    'provider_model' => $model->provider_model,
                    'prompt' => $prompt,
                    'aspect' => $aspect,
                    'duration' => $duration,
                ],
                'status' => GenerationJobStatus::Queued,
                'idempotency_key' => $idempotencyKey,
                'credit_cost' => $model->credit_cost,
                'credit_ledger_id' => $ledger->id,
            ]);
        });

        GenerateVideoJob::dispatch($job->id);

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
