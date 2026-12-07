<?php

declare(strict_types=1);

namespace App\Services\Voice;

use App\Enums\ApiKeyProvider;
use App\Enums\GenerationJobStatus;
use App\Enums\GenerationJobType;
use App\Exceptions\ProviderKeyException;
use App\Jobs\GenerateVoiceAudioJob;
use App\Jobs\GenerateVoiceScriptJob;
use App\Models\GenerationJob;
use App\Models\Project;
use App\Models\User;
use App\Models\Voice;
use App\Services\Keys\KeyPool;
use Illuminate\Support\Str;

final class VoiceStudioService
{
    public function __construct(
        private readonly KeyPool $keyPool,
    ) {
    }

    public function enqueueScript(
        User $user,
        Project $project,
        string $idea,
        float $durationMinutes,
        ?string $tone = null,
    ): GenerationJob {
        $this->assertHasGeminiKey($user);

        $job = GenerationJob::query()->create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'user_id' => $user->id,
            'type' => GenerationJobType::VoiceScript,
            'provider' => 'gemini',
            'model_slug' => 'gemini-flash-text',
            'payload' => [
                'idea' => $idea,
                'duration_minutes' => $durationMinutes,
                'tone' => $tone,
                'language_code' => $project->language_code,
            ],
            'status' => GenerationJobStatus::Queued,
            'idempotency_key' => sha1("voice_script|{$user->id}|{$project->id}|".md5($idea)."|{$durationMinutes}|".now()->format('YmdHis')),
        ]);

        GenerateVoiceScriptJob::dispatch($job->id);

        return $job;
    }

    public function enqueueAudio(
        User $user,
        Project $project,
        string $scriptText,
        Voice $voice,
        ?string $styleNote,
    ): GenerationJob {
        $this->assertHasGeminiKey($user);

        $job = GenerationJob::query()->create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'user_id' => $user->id,
            'type' => GenerationJobType::Tts,
            'target_type' => 'voice_project',
            'target_id' => $project->id,
            'provider' => 'gemini',
            'model_slug' => 'gemini-flash-tts',
            'payload' => [
                'script_text' => $scriptText,
                'voice_id' => $voice->id,
                'style_note' => $styleNote,
                'language_code' => $project->language_code,
            ],
            'status' => GenerationJobStatus::Queued,
            'idempotency_key' => sha1("voice_audio|{$user->id}|{$project->id}|".md5($scriptText)."|{$voice->id}|".now()->format('YmdHis')),
        ]);

        GenerateVoiceAudioJob::dispatch($job->id);

        return $job;
    }

    private function assertHasGeminiKey(User $user): void
    {
        $hasValid = $this->keyPool->acquire($user, ApiKeyProvider::Gemini) !== null;
        if (! $hasValid) {
            throw new ProviderKeyException(
                'Silakan pasang minimal 1 API key Google Gemini terlebih dahulu.',
                'NO_VALID_KEY',
                retryable: false,
                statusCode: 422,
            );
        }
    }
}
