<?php

declare(strict_types=1);

namespace App\Domain\Music\Actions;

use App\Domain\Music\Moderation\MusicPromptFilter;
use App\Domain\Music\Settings\MusicSettingsService;
use App\Enums\CreditReason;
use App\Exceptions\InsufficientCreditsException;
use App\Jobs\DispatchMugenTasksJob;
use App\Models\MusicAlbumTrack;
use App\Models\MusicGeneration;
use App\Models\Project;
use App\Models\User;
use App\Services\Credits\CreditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class CreateMusicGeneration
{
    public function __construct(
        private readonly MusicSettingsService $settings,
        private readonly MusicPromptFilter $promptFilter,
        private readonly CreditService $creditService,
    ) {
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function handle(
        User $user,
        array $input,
        ?Project $project = null,
        ?MusicAlbumTrack $albumTrack = null,
        bool $dispatchJob = true,
    ): MusicGeneration {
        if (! $this->settings->isEnabled()) {
            throw new InvalidArgumentException('Fitur Musik AI sedang dinonaktifkan sementara oleh administrator.');
        }

        $mode = ($input['mode'] ?? 'prompt') === 'lyrics' ? 'lyrics' : 'prompt';
        $isInstrumental = (bool) ($input['is_instrumental'] ?? false);
        $title = trim((string) ($input['title'] ?? ''));
        $prompt = trim((string) ($input['prompt'] ?? ''));
        $lyrics = trim((string) ($input['lyrics'] ?? ''));
        $styles = trim((string) ($input['styles'] ?? ''));
        $source = trim((string) ($input['source'] ?? 'manual'));

        if ($mode === 'prompt' && $prompt === '') {
            throw new InvalidArgumentException('Deskripsi ide lagu (prompt) wajib diisi.');
        }
        if ($mode === 'lyrics') {
            if (! $isInstrumental && $lyrics === '') {
                throw new InvalidArgumentException('Mode Custom Lyrics membutuhkan lirik lagu (atau aktifkan Instrumental).');
            }
            if ($styles === '') {
                throw new InvalidArgumentException('Tag gaya musik wajib diisi pada mode Custom Lyrics.');
            }
        }

        // Moderate BEFORE debiting credits.
        $moderation = $this->promptFilter->inspect([
            'title' => $title,
            'prompt' => $prompt,
            'lyrics' => $lyrics,
            'styles' => $styles,
        ]);

        if (! $moderation['allowed']) {
            MusicGeneration::query()->create([
                'uuid' => (string) Str::uuid(),
                'user_id' => $user->id,
                'project_id' => $project?->id,
                'album_track_id' => $albumTrack?->id,
                'mode' => $mode,
                'title' => $title !== '' ? $title : 'Ditolak Moderasi',
                'prompt' => $prompt !== '' ? $prompt : null,
                'lyrics' => $lyrics !== '' ? $lyrics : null,
                'styles' => $styles !== '' ? $styles : null,
                'is_instrumental' => $isInstrumental,
                'source' => in_array($source, ['manual', 'from_script', 'album'], true) ? $source : 'manual',
                'status' => 'blocked',
                'progress' => 0,
                'credit_cost' => 0,
                'error_message' => $moderation['reason'],
                'moderation_flags' => $moderation['matched'],
            ]);

            throw new InvalidArgumentException((string) $moderation['reason']);
        }

        if (! $this->settings->hasApiKey()) {
            throw new InvalidArgumentException('API Key MuGen belum dikonfigurasi oleh admin. Hubungi administrator.');
        }

        $creditCost = $this->resolveCreditCost($user);

        $generation = DB::transaction(function () use (
            $user,
            $project,
            $albumTrack,
            $mode,
            $title,
            $prompt,
            $lyrics,
            $styles,
            $isInstrumental,
            $source,
            $creditCost,
            $moderation,
        ): MusicGeneration {
            $uuid = (string) Str::uuid();
            $creditRef = null;

            $generation = MusicGeneration::query()->create([
                'uuid' => $uuid,
                'user_id' => $user->id,
                'project_id' => $project?->id,
                'album_track_id' => $albumTrack?->id,
                'mode' => $mode,
                'title' => $title !== '' ? mb_substr($title, 0, 100) : 'Lagu AI Tanpa Judul',
                'prompt' => $prompt !== '' ? $prompt : null,
                'lyrics' => $lyrics !== '' ? $lyrics : null,
                'styles' => $styles !== '' ? $styles : null,
                'is_instrumental' => $isInstrumental,
                'source' => in_array($source, ['manual', 'from_script', 'album'], true) ? $source : 'manual',
                'status' => 'queued',
                'progress' => 5,
                'credit_cost' => $creditCost,
                'moderation_flags' => $moderation['matched'] !== [] ? $moderation['matched'] : null,
            ]);

            if ($creditCost > 0) {
                $idempotencyKey = "music:charge:{$uuid}";
                $this->creditService->charge(
                    user: $user,
                    amount: $creditCost,
                    reason: CreditReason::MusicGenerate,
                    idempotencyKey: $idempotencyKey,
                    refType: 'music_gen',
                    refId: $generation->id,
                    note: "Generate Lagu AI: {$generation->title}",
                );
                $creditRef = $idempotencyKey;
                $generation->forceFill(['credit_ref' => $creditRef])->save();
            }

            if ($albumTrack !== null) {
                $albumTrack->forceFill(['status' => 'music_queued'])->save();
            }

            return $generation;
        });

        if ($dispatchJob) {
            DispatchMugenTasksJob::dispatch()->onQueue('music');
        }

        return $generation->fresh(['files', 'albumTrack']);
    }

    private function resolveCreditCost(User $user): int
    {
        if ($this->settings->freeTrialEnabled()) {
            $hasPrevious = MusicGeneration::query()
                ->where('user_id', $user->id)
                ->where('status', '!=', 'blocked')
                ->exists();

            if (! $hasPrevious) {
                return 0;
            }
        }

        return $this->settings->creditCost();
    }
}
