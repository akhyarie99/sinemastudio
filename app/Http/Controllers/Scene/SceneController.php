<?php

declare(strict_types=1);

namespace App\Http\Controllers\Scene;

use App\Enums\ApiKeyProvider;
use App\Enums\GenerationJobStatus;
use App\Enums\GenerationJobType;
use App\Exceptions\ProviderKeyException;
use App\Http\Controllers\Controller;
use App\Jobs\GenerateTtsJob;
use App\Models\GenerationJob;
use App\Models\Scene;
use App\Models\User;
use App\Services\Keys\KeyPool;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

final class SceneController extends Controller
{
    public function __construct(
        private readonly KeyPool $keyPool,
    ) {
    }

    public function update(Request $request, Scene $scene): JsonResponse
    {
        Gate::authorize('update', $scene);

        /** @var array<string, mixed> $validated */
        $validated = $request->validate([
            'title' => ['sometimes', 'string', 'max:200'],
            'narration' => ['sometimes', 'string', 'max:5000'],
            'emotion_note' => ['sometimes', 'nullable', 'string', 'max:200'],
        ]);

        $scene->fill($validated)->save();

        return response()->json(['scene' => $scene->fresh()]);
    }

    public function generateVoice(Request $request, Scene $scene): JsonResponse
    {
        Gate::authorize('update', $scene);

        /** @var User $user */
        $user = $request->user();
        if ($this->keyPool->acquire($user, ApiKeyProvider::Gemini) === null) {
            throw new ProviderKeyException('Pasang minimal 1 API key Google Gemini terlebih dahulu.', 'NO_VALID_KEY');
        }

        $job = GenerationJob::query()->create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $scene->project_id,
            'user_id' => $user->id,
            'type' => GenerationJobType::Tts,
            'target_type' => 'scene',
            'target_id' => $scene->id,
            'provider' => 'gemini',
            'model_slug' => 'gemini-flash-tts',
            'payload' => ['scene_id' => $scene->id],
            'status' => GenerationJobStatus::Queued,
            'idempotency_key' => sha1("scene_tts|{$user->id}|{$scene->id}|".now()->format('YmdHis')),
        ]);

        GenerateTtsJob::dispatch($job->id);

        return response()->json(['job' => $job], 202);
    }
}
