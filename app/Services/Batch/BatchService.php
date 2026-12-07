<?php

declare(strict_types=1);

namespace App\Services\Batch;

use App\Enums\ApiKeyProvider;
use App\Enums\ApiKeyStatus;
use App\Enums\GenerationJobStatus;
use App\Enums\GenerationJobType;
use App\Exceptions\ProviderKeyException;
use App\Jobs\GenerateImageJob;
use App\Jobs\GenerateTtsJob;
use App\Models\GenerationBatch;
use App\Models\GenerationJob;
use App\Models\Project;
use App\Models\Scene;
use App\Models\Shot;
use App\Models\User;
use App\Models\UserApiKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class BatchService
{
    /**
     * Start a batch of TTS + Image jobs in scene-by-shot order with staggered delays.
     *
     * @param  list<int>  $sceneVoiceIds
     * @param  list<int>  $shotImageIds
     */
    public function start(
        User $user,
        Project $project,
        array $sceneVoiceIds,
        array $shotImageIds,
        int $gapSeconds = 10,
        string $aspect = '16:9',
        string $imageRoute = 'cloudflare',
    ): GenerationBatch {
        if ($sceneVoiceIds !== []) {
            $hasGemini = UserApiKey::query()
                ->where('user_id', $user->id)
                ->where('provider', ApiKeyProvider::Gemini)
                ->where('status', ApiKeyStatus::Valid)
                ->exists();
            if (! $hasGemini) {
                throw new ProviderKeyException('Pasang API key Google Gemini untuk generate Voice Over.', 'NO_VALID_KEY');
            }
        }

        if ($shotImageIds !== [] && $imageRoute === 'cloudflare') {
            $hasCf = UserApiKey::query()
                ->where('user_id', $user->id)
                ->where('provider', ApiKeyProvider::Cloudflare)
                ->where('status', ApiKeyStatus::Valid)
                ->exists();
            if (! $hasCf) {
                throw new ProviderKeyException('Pasang API key Cloudflare Workers AI untuk generate gambar gratis.', 'NO_VALID_KEY');
            }
        }

        $scenes = $project->scenes()->with('shots')->orderBy('position')->get();
        $voiceSet = array_flip($sceneVoiceIds);
        $shotSet = array_flip($shotImageIds);

        /** @var list<array{kind: 'tts'|'image', target_id: int}> $items */
        $items = [];
        foreach ($scenes as $scene) {
            if (isset($voiceSet[$scene->id])) {
                $items[] = ['kind' => 'tts', 'target_id' => $scene->id];
            }
            foreach ($scene->shots as $shot) {
                if (isset($shotSet[$shot->id])) {
                    $items[] = ['kind' => 'image', 'target_id' => $shot->id];
                }
            }
        }

        $cfKeyCount = max(
            1,
            UserApiKey::query()
                ->where('user_id', $user->id)
                ->where('provider', ApiKeyProvider::Cloudflare)
                ->where('status', ApiKeyStatus::Valid)
                ->count(),
        );

        $batch = DB::transaction(function () use ($user, $project, $gapSeconds, $items): GenerationBatch {
            return GenerationBatch::query()->create([
                'uuid' => (string) Str::uuid(),
                'project_id' => $project->id,
                'user_id' => $user->id,
                'status' => $items === [] ? 'done' : 'running',
                'gap_seconds' => $gapSeconds,
                'total' => count($items),
                'done' => 0,
                'failed' => 0,
                'started_at' => now(),
                'finished_at' => $items === [] ? now() : null,
            ]);
        });

        foreach ($items as $index => $item) {
            $delaySec = (int) floor(($index * $gapSeconds) / $cfKeyCount);

            if ($item['kind'] === 'tts') {
                $job = GenerationJob::query()->create([
                    'uuid' => (string) Str::uuid(),
                    'batch_id' => $batch->id,
                    'project_id' => $project->id,
                    'user_id' => $user->id,
                    'type' => GenerationJobType::Tts,
                    'target_type' => 'scene',
                    'target_id' => $item['target_id'],
                    'provider' => 'gemini',
                    'model_slug' => 'gemini-flash-tts',
                    'payload' => ['scene_id' => $item['target_id']],
                    'status' => GenerationJobStatus::Queued,
                    'idempotency_key' => sha1("batch:{$batch->id}:tts:{$item['target_id']}"),
                ]);

                GenerateTtsJob::dispatch($job->id)->delay(now()->addSeconds($delaySec));
            } else {
                $job = GenerationJob::query()->create([
                    'uuid' => (string) Str::uuid(),
                    'batch_id' => $batch->id,
                    'project_id' => $project->id,
                    'user_id' => $user->id,
                    'type' => GenerationJobType::Image,
                    'target_type' => 'shot',
                    'target_id' => $item['target_id'],
                    'provider' => $imageRoute,
                    'model_slug' => $imageRoute === 'cloudflare' ? 'flux-1-schnell-cf' : 'z-image-pro',
                    'payload' => [
                        'shot_id' => $item['target_id'],
                        'aspect' => $aspect,
                        'route' => $imageRoute,
                    ],
                    'status' => GenerationJobStatus::Queued,
                    'idempotency_key' => sha1("batch:{$batch->id}:image:{$item['target_id']}"),
                ]);

                GenerateImageJob::dispatch($job->id)->delay(now()->addSeconds($delaySec));
            }
        }

        return $batch;
    }

    public function cancel(GenerationBatch $batch): GenerationBatch
    {
        $batch->forceFill([
            'status' => 'cancelled',
            'finished_at' => now(),
        ])->save();

        GenerationJob::query()
            ->where('batch_id', $batch->id)
            ->where('status', GenerationJobStatus::Queued)
            ->update([
                'status' => GenerationJobStatus::Cancelled->value,
                'finished_at' => now(),
            ]);

        return $batch->fresh() ?? $batch;
    }

    public function retryFailed(User $user, GenerationBatch $batch): GenerationBatch
    {
        $failedJobs = GenerationJob::query()
            ->where('batch_id', $batch->id)
            ->where('status', GenerationJobStatus::Failed)
            ->get();

        if ($failedJobs->isEmpty()) {
            return $batch;
        }

        $sceneVoiceIds = [];
        $shotImageIds = [];
        $aspect = $batch->project->aspect_ratio;

        foreach ($failedJobs as $job) {
            if ($job->type === GenerationJobType::Tts && $job->target_id !== null) {
                $sceneVoiceIds[] = $job->target_id;
            } elseif ($job->type === GenerationJobType::Image && $job->target_id !== null) {
                $shotImageIds[] = $job->target_id;
                $aspect = (string) ($job->payload['aspect'] ?? $aspect);
            }
        }

        return $this->start(
            user: $user,
            project: $batch->project,
            sceneVoiceIds: $sceneVoiceIds,
            shotImageIds: $shotImageIds,
            gapSeconds: $batch->gap_seconds,
            aspect: $aspect,
        );
    }

    public function recordJobCompletion(?int $batchId, bool $succeeded): void
    {
        if ($batchId === null) {
            return;
        }

        DB::transaction(function () use ($batchId, $succeeded): void {
            /** @var GenerationBatch|null $batch */
            $batch = GenerationBatch::query()->whereKey($batchId)->lockForUpdate()->first();
            if ($batch === null) {
                return;
            }

            if ($succeeded) {
                $batch->done += 1;
            } else {
                $batch->failed += 1;
            }

            if (($batch->done + $batch->failed) >= $batch->total && $batch->status !== 'cancelled') {
                $batch->status = 'done';
                $batch->finished_at = now();
            }

            $batch->save();
            $this->recalculateProjectProgress($batch->project);
        });
    }

    public function recalculateProjectProgress(Project $project): void
    {
        $sceneIds = $project->scenes()->pluck('id');
        if ($sceneIds->isEmpty()) {
            return;
        }

        $totalVoices = $sceneIds->count();
        $readyVoices = Scene::query()->whereIn('id', $sceneIds)->where('voice_status', 'ready')->count();
        $totalShots = Shot::query()->whereIn('scene_id', $sceneIds)->count();
        $readyShots = Shot::query()->whereIn('scene_id', $sceneIds)->where('image_status', 'ready')->count();

        $total = $totalVoices + $totalShots;
        $ready = $readyVoices + $readyShots;
        $pct = $total > 0 ? (int) round(($ready / $total) * 100) : 0;

        $project->forceFill(['progress_pct' => min(100, $pct)])->save();
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(GenerationBatch $batch): array
    {
        $batch->refresh();

        return [
            'uuid' => $batch->uuid,
            'status' => $batch->status,
            'total' => $batch->total,
            'done' => $batch->done,
            'failed' => $batch->failed,
            'gap_seconds' => $batch->gap_seconds,
            'finished_at' => $batch->finished_at?->toIso8601String(),
        ];
    }
}
