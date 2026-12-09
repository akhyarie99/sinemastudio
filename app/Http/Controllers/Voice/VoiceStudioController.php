<?php

declare(strict_types=1);

namespace App\Http\Controllers\Voice;

use App\Enums\ProjectType;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\Project;
use App\Models\User;
use App\Models\Voice;
use App\Services\Studio\ArabicTashkeelService;
use App\Services\Studio\AssetService;
use App\Services\Voice\VoiceStudioService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

final class VoiceStudioController extends Controller
{
    public function __construct(
        private readonly VoiceStudioService $voiceStudioService,
        private readonly AssetService $assetService,
    ) {
    }

    public function show(Request $request, Project $project): Response
    {
        Gate::authorize('view', $project);

        if ($project->type !== ProjectType::Voice) {
            abort(404);
        }

        $project->load('voice');

        $audioUrl = null;
        $audioDurationMs = (int) ($project->render_settings['voice_audio_duration_ms'] ?? 0);
        $assetId = $project->render_settings['voice_audio_asset_id'] ?? null;

        if (is_numeric($assetId)) {
            $asset = Asset::query()->whereKey((int) $assetId)->where('user_id', $project->user_id)->first();
            if ($asset !== null) {
                $audioUrl = $this->assetService->signedUrl($asset);
                $audioDurationMs = (int) ($asset->duration_ms ?? $audioDurationMs);
            }
        }

        return Inertia::render('Voice/Studio', [
            'project' => $project,
            'audio_url' => $audioUrl,
            'audio_duration_ms' => $audioDurationMs,
        ]);
    }

    public function generateScript(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        if ($project->type !== ProjectType::Voice) {
            abort(404);
        }

        $maxDuration = (int) config('studio.voice.max_duration_minutes', 15);

        /** @var array{idea: string, duration_minutes: float, language_code?: string|null, tone?: string|null} $validated */
        $validated = $request->validate([
            'idea' => ['required', 'string', 'min:3', 'max:1000'],
            'duration_minutes' => ['required', 'numeric', 'min:0.5', "max:{$maxDuration}"],
            'language_code' => ['nullable', 'string', 'max:8'],
            'tone' => ['nullable', 'string', 'max:120'],
        ]);

        if (! empty($validated['language_code'])) {
            $project->forceFill(['language_code' => $validated['language_code']])->save();
        }

        /** @var User $user */
        $user = $request->user();
        $job = $this->voiceStudioService->enqueueScript(
            user: $user,
            project: $project,
            idea: $validated['idea'],
            durationMinutes: (float) $validated['duration_minutes'],
            tone: $validated['tone'] ?? null,
        );

        return response()->json(['job' => $job], 202);
    }

    public function generateAudio(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        if ($project->type !== ProjectType::Voice) {
            abort(404);
        }

        $maxChars = (int) config('studio.voice.max_script_chars', 15000);

        /** @var array{script_text: string, voice_id: int, style_note?: string|null} $validated */
        $validated = $request->validate([
            'script_text' => ['required', 'string', 'min:5', "max:{$maxChars}"],
            'voice_id' => ['required', 'integer', 'exists:voices,id'],
            'style_note' => ['nullable', 'string', 'max:250'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $voice = Voice::query()->findOrFail((int) $validated['voice_id']);

        $job = $this->voiceStudioService->enqueueAudio(
            user: $user,
            project: $project,
            scriptText: $validated['script_text'],
            voice: $voice,
            styleNote: $validated['style_note'] ?? null,
        );

        return response()->json(['job' => $job], 202);
    }

    public function vocalizeArabic(Request $request, ArabicTashkeelService $tashkeel): JsonResponse
    {
        /** @var array{text: string} $validated */
        $validated = $request->validate([
            'text' => ['required', 'string', 'min:2', 'max:15000'],
        ]);

        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'vocalized_text' => $tashkeel->vocalize($user, $validated['text']),
        ]);
    }
}
