<?php

declare(strict_types=1);

namespace App\Http\Controllers\Batch;

use App\Http\Controllers\Controller;
use App\Models\GenerationBatch;
use App\Models\Project;
use App\Models\User;
use App\Services\Batch\BatchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class BatchController extends Controller
{
    public function __construct(
        private readonly BatchService $batchService,
    ) {
    }

    public function store(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        /** @var array{scene_voice_ids?: list<int>, shot_image_ids?: list<int>, gap_seconds?: int, aspect?: string, route?: string} $validated */
        $validated = $request->validate([
            'scene_voice_ids' => ['nullable', 'array'],
            'scene_voice_ids.*' => ['integer'],
            'shot_image_ids' => ['nullable', 'array'],
            'shot_image_ids.*' => ['integer'],
            'gap_seconds' => ['nullable', 'integer', Rule::in([5, 10, 15, 20])],
            'aspect' => ['nullable', Rule::in(['16:9', '9:16', '1:1', '4:3'])],
            'route' => ['nullable', Rule::in(['cloudflare', 'pro'])],
        ]);

        /** @var User $user */
        $user = $request->user();

        $batch = $this->batchService->start(
            user: $user,
            project: $project,
            sceneVoiceIds: array_map('intval', $validated['scene_voice_ids'] ?? []),
            shotImageIds: array_map('intval', $validated['shot_image_ids'] ?? []),
            gapSeconds: (int) ($validated['gap_seconds'] ?? config('studio.batch.default_gap_seconds', 10)),
            aspect: $validated['aspect'] ?? $project->aspect_ratio,
            imageRoute: $validated['route'] ?? 'cloudflare',
        );

        return response()->json(['batch' => $batch], 202);
    }

    public function cancel(GenerationBatch $batch): JsonResponse
    {
        Gate::authorize('update', $batch);

        return response()->json([
            'batch' => $this->batchService->cancel($batch),
        ]);
    }

    public function retryFailed(Request $request, GenerationBatch $batch): JsonResponse
    {
        Gate::authorize('update', $batch);

        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'batch' => $this->batchService->retryFailed($user, $batch),
        ], 202);
    }

    public function stream(Request $request, GenerationBatch $batch): StreamedResponse
    {
        Gate::authorize('view', $batch);

        $once = $request->boolean('once') || app()->runningUnitTests();

        return response()->stream(function () use ($batch, $once): void {
            $iterations = $once ? 1 : 60;

            for ($i = 0; $i < $iterations; $i++) {
                $payload = $this->batchService->snapshot($batch);
                echo "event: progress\n";
                echo 'data: '.json_encode($payload)."\n\n";

                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();

                if ($once || in_array($payload['status'], ['done', 'cancelled'], true) || connection_aborted() !== 0) {
                    break;
                }

                sleep(1);
            }
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'X-Accel-Buffering' => 'no',
        ]);
    }
}
