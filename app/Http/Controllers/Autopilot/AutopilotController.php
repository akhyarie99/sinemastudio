<?php

declare(strict_types=1);

namespace App\Http\Controllers\Autopilot;

use App\Enums\ProjectType;
use App\Enums\ScheduleItemStatus;
use App\Enums\ScheduleStatus;
use App\Http\Controllers\Controller;
use App\Models\ContentSchedule;
use App\Models\ContentScheduleItem;
use App\Models\User;
use App\Models\YoutubeChannel;
use App\Models\YoutubePublishJob;
use App\Services\Autopilot\AutopilotRunnerService;
use App\Services\Render\RenderQuotaService;
use App\Services\Studio\AssetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\Process\Process;

final class AutopilotController extends Controller
{
    public function __construct(
        private readonly AutopilotRunnerService $runner,
        private readonly AssetService $assetService,
        private readonly RenderQuotaService $renderQuotaService,
    ) {
    }

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        return Inertia::render('Autopilot/Index', [
            'schedules' => $this->serializeSchedules($user),
            'youtube_channels' => $this->serializeYoutubeChannels($user),
            'free_renders_left' => $this->renderQuotaService->remainingFreeToday($user),
            'ffmpeg_available' => $this->checkFfmpegAvailable(),
        ]);
    }

    public function list(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'schedules' => $this->serializeSchedules($user),
            'free_renders_left' => $this->renderQuotaService->remainingFreeToday($user),
            'credit_balance' => $user->credit_balance,
        ]);
    }

    public function generateTopics(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        /** @var array{base_topic: string, count: int, language_code?: string|null} $validated */
        $validated = $request->validate([
            'base_topic' => ['required', 'string', 'min:3', 'max:250'],
            'count' => ['required', 'integer', 'min:1', 'max:30'],
            'language_code' => ['nullable', 'string', 'max:8'],
        ]);

        $topics = $this->runner->expandTopicsForCount(
            $user,
            trim($validated['base_topic']),
            (int) $validated['count'],
            (string) ($validated['language_code'] ?? 'id'),
        );

        return response()->json(['topics' => $topics]);
    }

    public function store(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        /** @var array{
         *   title: string,
         *   window_days: int,
         *   start_date: string,
         *   daily_time: string,
         *   project_type: string,
         *   duration_minutes: float|int,
         *   aspect_ratio: string,
         *   language_code: string,
         *   niche_id?: int|null,
         *   visual_style_id?: int|null,
         *   motion_style_id?: int|null,
         *   voice_id?: int|null,
         *   tone?: string|null,
         *   auto_render?: bool,
         *   use_credit_if_quota_empty?: bool,
         *   start_now?: bool,
         *   items: list<array{
         *     topic: string,
         *     project_type?: string,
         *     scheduled_date?: string|null,
         *     daily_time?: string|null,
         *     auto_render?: bool|null,
         *     use_credit_if_quota_empty?: bool|null,
         *     duration_minutes?: float|int|null
         *   }>
         * } $validated
         */
        $validated = $request->validate([
            'title' => ['required', 'string', 'min:2', 'max:160'],
            'window_days' => ['required', 'integer', 'min:1', 'max:30'],
            'start_date' => ['required', 'date'],
            'daily_time' => ['required', 'regex:/^\d{2}:\d{2}$/'],
            'project_type' => ['required', Rule::in(['video', 'voice', 'motion', 'visualizer'])],
            'duration_minutes' => ['required', 'numeric', 'min:0.5', 'max:15'],
            'aspect_ratio' => ['required', Rule::in(['16:9', '9:16', '1:1', '4:5'])],
            'language_code' => ['required', 'string', 'max:8'],
            'niche_id' => ['nullable', 'integer', 'exists:niches,id'],
            'visual_style_id' => ['nullable', 'integer', 'exists:visual_styles,id'],
            'motion_style_id' => ['nullable', 'integer', 'exists:motion_styles,id'],
            'voice_id' => ['nullable', 'integer', 'exists:voices,id'],
            'tone' => ['nullable', 'string', 'max:120'],
            'auto_render' => ['boolean'],
            'use_credit_if_quota_empty' => ['boolean'],
            'start_now' => ['boolean'],
            'youtube_channel_uuid' => ['nullable', 'uuid'],
            'youtube_auto_publish' => ['boolean'],
            'youtube_privacy' => ['nullable', Rule::in(['private', 'unlisted', 'public'])],
            'youtube_category_id' => ['nullable', 'string', 'max:10'],
            'youtube_jitter_minutes' => ['nullable', 'integer', 'min:0', 'max:120'],
            'items' => ['required', 'array', 'min:1', 'max:60'],
            'items.*.topic' => ['required', 'string', 'min:3', 'max:300'],
            'items.*.project_type' => ['nullable', Rule::in(['video', 'voice', 'motion', 'visualizer'])],
            'items.*.scheduled_date' => ['nullable', 'date'],
            'items.*.daily_time' => ['nullable', 'regex:/^\d{2}:\d{2}$/'],
            'items.*.auto_render' => ['nullable', 'boolean'],
            'items.*.use_credit_if_quota_empty' => ['nullable', 'boolean'],
            'items.*.duration_minutes' => ['nullable', 'numeric', 'min:0.5', 'max:15'],
        ]);

        $timezone = (string) config('studio.timezone', 'Asia/Jakarta');
        $defaultAutoRender = (bool) ($validated['auto_render'] ?? false);
        $defaultUseCredit = (bool) ($validated['use_credit_if_quota_empty'] ?? false);
        $slots = AutopilotRunnerService::buildDailySlots(
            $validated['start_date'],
            $validated['daily_time'],
            count($validated['items']),
            $timezone,
        );

        $youtubeChannel = null;
        if (! empty($validated['youtube_channel_uuid'])) {
            $youtubeChannel = YoutubeChannel::query()
                ->where('user_id', $user->id)
                ->where('uuid', $validated['youtube_channel_uuid'])
                ->first();
        }
        $youtubeAutoPublish = $youtubeChannel !== null && (bool) ($validated['youtube_auto_publish'] ?? false);

        $schedule = DB::transaction(function () use ($user, $validated, $timezone, $defaultAutoRender, $defaultUseCredit, $slots, $youtubeChannel, $youtubeAutoPublish): ContentSchedule {
            $schedule = ContentSchedule::query()->create([
                'uuid' => (string) Str::uuid(),
                'user_id' => $user->id,
                'title' => trim($validated['title']),
                'status' => ScheduleStatus::Active,
                'window_days' => (int) $validated['window_days'],
                'auto_render' => $defaultAutoRender,
                'use_credit_if_quota_empty' => $defaultUseCredit,
                'aspect_ratio' => $validated['aspect_ratio'],
                'language_code' => $validated['language_code'],
                'timezone' => $timezone,
                'youtube_channel_id' => $youtubeChannel?->id,
                'youtube_auto_publish' => $youtubeAutoPublish,
                'youtube_privacy' => (string) ($validated['youtube_privacy'] ?? $youtubeChannel?->default_privacy ?? 'private'),
                'youtube_category_id' => (string) ($validated['youtube_category_id'] ?? $youtubeChannel?->default_category_id ?? '24'),
                'youtube_jitter_minutes' => (int) ($validated['youtube_jitter_minutes'] ?? 25),
            ]);

            foreach ($validated['items'] as $idx => $row) {
                $scheduledAt = $slots[$idx];
                if (! empty($row['scheduled_date'])) {
                    $hm = $row['daily_time'] ?? $validated['daily_time'];
                    $scheduledAt = \Carbon\CarbonImmutable::parse("{$row['scheduled_date']} {$hm}", $timezone)->utc();
                }

                ContentScheduleItem::query()->create([
                    'uuid' => (string) Str::uuid(),
                    'schedule_id' => $schedule->id,
                    'user_id' => $user->id,
                    'position' => $idx + 1,
                    'scheduled_for' => $scheduledAt,
                    'project_type' => $row['project_type'] ?? $validated['project_type'],
                    'topic' => trim($row['topic']),
                    'tone' => $validated['tone'] ?? null,
                    'duration_minutes' => (float) ($row['duration_minutes'] ?? $validated['duration_minutes']),
                    'aspect_ratio' => $validated['aspect_ratio'],
                    'language_code' => $validated['language_code'],
                    'niche_id' => $validated['niche_id'] ?? null,
                    'visual_style_id' => $validated['visual_style_id'] ?? null,
                    'motion_style_id' => $validated['motion_style_id'] ?? null,
                    'voice_id' => $validated['voice_id'] ?? null,
                    'auto_render' => array_key_exists('auto_render', $row) && $row['auto_render'] !== null
                        ? (bool) $row['auto_render']
                        : $defaultAutoRender,
                    'use_credit_if_quota_empty' => array_key_exists('use_credit_if_quota_empty', $row) && $row['use_credit_if_quota_empty'] !== null
                        ? (bool) $row['use_credit_if_quota_empty']
                        : $defaultUseCredit,
                    'status' => ScheduleItemStatus::Pending,
                    'current_step' => 'Menunggu antrean jadwal...',
                ]);
            }

            return $schedule;
        });

        $startNow = (bool) ($validated['start_now'] ?? false);
        if ($startNow) {
            $this->runner->dispatchDueItems($user->id, true);
        }

        return response()->json([
            'schedule' => $this->serializeSchedule($schedule->refresh()),
            'message' => $startNow ? 'Jadwal dibuat dan item pertama langsung diproses.' : 'Jadwal konten tersimpan.',
        ], 201);
    }

    public function runNow(Request $request, ContentSchedule $schedule): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeScheduleOwner($user, $schedule);

        if ($schedule->status === ScheduleStatus::Paused) {
            $schedule->forceFill(['status' => ScheduleStatus::Active])->save();
        }

        $dispatched = $this->runner->dispatchDueItems($user->id, true);

        return response()->json([
            'dispatched' => $dispatched,
            'schedules' => $this->serializeSchedules($user),
        ]);
    }

    public function toggle(Request $request, ContentSchedule $schedule): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeScheduleOwner($user, $schedule);

        $next = $schedule->status === ScheduleStatus::Paused ? ScheduleStatus::Active : ScheduleStatus::Paused;
        $schedule->forceFill(['status' => $next])->save();

        if ($next === ScheduleStatus::Active) {
            $this->runner->dispatchDueItems($user->id, false);
        }

        return response()->json([
            'schedule' => $this->serializeSchedule($schedule->refresh()),
        ]);
    }

    public function destroy(Request $request, ContentSchedule $schedule): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeScheduleOwner($user, $schedule);

        $schedule->delete();

        return response()->json(['message' => 'Jadwal dihapus.']);
    }

    public function approveRender(Request $request, ContentScheduleItem $item): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeItemOwner($user, $item);

        $allowCredit = (bool) $request->boolean('allow_credit_fallback', false);
        $updated = $this->runner->approveAndRender($item, $allowCredit);

        return response()->json([
            'item' => $this->serializeItem($updated),
            'schedules' => $this->serializeSchedules($user),
        ]);
    }

    public function retryItem(Request $request, ContentScheduleItem $item): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeItemOwner($user, $item);

        $item->forceFill([
            'status' => ScheduleItemStatus::Pending,
            'current_step' => 'Menunggu antrean ulang...',
            'error_message' => null,
            'retry_count' => $item->retry_count + 1,
        ])->save();

        if ($item->schedule->status !== ScheduleStatus::Active) {
            $item->schedule->forceFill(['status' => ScheduleStatus::Active])->save();
        }

        $this->runner->dispatchDueItems($user->id, true);

        return response()->json([
            'schedules' => $this->serializeSchedules($user),
            'message' => 'Item dilanjutkan dari tahap yang belum lengkap.',
        ]);
    }

    public function retryAllFailed(Request $request, ContentSchedule $schedule): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeScheduleOwner($user, $schedule);

        $failedItems = ContentScheduleItem::query()
            ->where('schedule_id', $schedule->id)
            ->where('status', ScheduleItemStatus::Failed)
            ->orderBy('position')
            ->get();

        if ($failedItems->isEmpty()) {
            return response()->json([
                'message' => 'Tidak ada item gagal pada jadwal ini.',
            ], 422);
        }

        foreach ($failedItems as $failed) {
            $failed->forceFill([
                'status' => ScheduleItemStatus::Pending,
                'current_step' => 'Menunggu antrean lanjutan (Smart Resume)...',
                'error_message' => null,
                'retry_count' => $failed->retry_count + 1,
            ])->save();
        }

        if ($schedule->status !== ScheduleStatus::Active) {
            $schedule->forceFill(['status' => ScheduleStatus::Active])->save();
        }

        $dispatched = $this->runner->dispatchDueItems($user->id, true);

        return response()->json([
            'resumed_count' => $failedItems->count(),
            'dispatched' => $dispatched,
            'schedules' => $this->serializeSchedules($user),
            'message' => "{$failedItems->count()} item yang gagal masuk antrean lanjutan berurutan (aset yang sudah jadi tidak diulang).",
        ]);
    }

    public function cancelItem(Request $request, ContentScheduleItem $item): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeItemOwner($user, $item);

        $item->forceFill([
            'status' => ScheduleItemStatus::Cancelled,
            'current_step' => 'Dibatalkan oleh pengguna.',
        ])->save();

        return response()->json([
            'schedules' => $this->serializeSchedules($user),
        ]);
    }

    private function authorizeScheduleOwner(User $user, ContentSchedule $schedule): void
    {
        if ($schedule->user_id !== $user->id) {
            abort(403);
        }
    }

    private function authorizeItemOwner(User $user, ContentScheduleItem $item): void
    {
        if ($item->user_id !== $user->id) {
            abort(403);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function serializeSchedules(User $user): array
    {
        return ContentSchedule::query()
            ->where('user_id', $user->id)
            ->with(['items.project', 'items.outputAsset'])
            ->latest('id')
            ->get()
            ->map(fn (ContentSchedule $s): array => $this->serializeSchedule($s))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeSchedule(ContentSchedule $schedule): array
    {
        $schedule->loadMissing(['items.project', 'items.outputAsset', 'youtubeChannel']);

        return [
            'uuid' => $schedule->uuid,
            'title' => $schedule->title,
            'status' => $schedule->status->value,
            'window_days' => $schedule->window_days,
            'auto_render' => $schedule->auto_render,
            'use_credit_if_quota_empty' => $schedule->use_credit_if_quota_empty,
            'aspect_ratio' => $schedule->aspect_ratio,
            'language_code' => $schedule->language_code,
            'timezone' => $schedule->timezone,
            'youtube_channel_uuid' => $schedule->youtubeChannel?->uuid,
            'youtube_channel_title' => $schedule->youtubeChannel?->channel_title,
            'youtube_auto_publish' => (bool) $schedule->youtube_auto_publish,
            'youtube_privacy' => $schedule->youtube_privacy,
            'youtube_jitter_minutes' => $schedule->youtube_jitter_minutes,
            'created_at' => $schedule->created_at?->toIso8601String(),
            'items' => $schedule->items->map(fn (ContentScheduleItem $i): array => $this->serializeItem($i))->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeItem(ContentScheduleItem $item): array
    {
        $item->loadMissing(['project', 'outputAsset']);
        $project = $item->project;

        $studioUrl = null;
        if ($project !== null) {
            $studioUrl = match ($project->type) {
                ProjectType::Voice => "/voice/{$project->uuid}",
                ProjectType::Motion => "/motion/{$project->uuid}",
                ProjectType::Visualizer => "/visualizer/{$project->uuid}",
                ProjectType::Video => "/projects/{$project->uuid}/storyboard",
            };
        }

        $tz = (string) config('studio.timezone', 'Asia/Jakarta');

        $ytJob = YoutubePublishJob::query()
            ->with('channel:id,uuid,channel_title,category_tag')
            ->where('source_type', 'autopilot_item')
            ->where('source_id', $item->id)
            ->latest('id')
            ->first();

        return [
            'uuid' => $item->uuid,
            'position' => $item->position,
            'scheduled_for' => $item->scheduled_for->setTimezone($tz)->format('d M Y, H:i').' WIB',
            'scheduled_for_iso' => $item->scheduled_for->toIso8601String(),
            'project_type' => $item->project_type->value,
            'topic' => $item->topic,
            'duration_minutes' => $item->duration_minutes,
            'aspect_ratio' => $item->aspect_ratio,
            'auto_render' => $item->auto_render,
            'use_credit_if_quota_empty' => $item->use_credit_if_quota_empty,
            'status' => $item->status->value,
            'current_step' => $item->current_step,
            'qa_report' => $item->qa_report,
            'error_message' => $item->error_message,
            'project_uuid' => $project?->uuid,
            'project_title' => $project?->title,
            'project_seo' => $project?->seo,
            'studio_url' => $studioUrl,
            'output_url' => $item->outputAsset !== null ? $this->assetService->signedUrl($item->outputAsset) : null,
            'output_asset_uuid' => $item->outputAsset?->uuid,
            'output_mime' => $item->outputAsset?->mime,
            'output_ext' => $item->outputAsset !== null ? pathinfo($item->outputAsset->path, PATHINFO_EXTENSION) : null,
            'output_is_archived' => $item->outputAsset?->isArchivedToDrive() ?? false,
            'output_drive_url' => $item->outputAsset?->drive_web_url,
            'youtube_job' => $ytJob ? [
                'uuid' => $ytJob->uuid,
                'status' => $ytJob->status,
                'youtube_url' => $ytJob->youtube_url,
                'channel_title' => $ytJob->channel?->channel_title,
                'publish_at' => $ytJob->publish_at?->setTimezone($tz)->format('d M Y, H:i').($ytJob->publish_at ? ' WIB' : ''),
                'error_message' => $ytJob->error_message,
            ] : null,
            'completed_at' => $item->completed_at?->setTimezone($tz)->format('d M Y, H:i'),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function serializeYoutubeChannels(User $user): array
    {
        return $user->youtubeChannels()
            ->orderBy('channel_title')
            ->get()
            ->map(fn (YoutubeChannel $c): array => [
                'uuid' => $c->uuid,
                'channel_title' => $c->channel_title,
                'channel_handle' => $c->channel_handle,
                'category_tag' => $c->category_tag,
                'default_privacy' => $c->default_privacy,
                'default_category_id' => $c->default_category_id,
                'thumbnail_url' => $c->thumbnail_url,
            ])
            ->values()
            ->all();
    }

    private function checkFfmpegAvailable(): bool
    {
        $ffmpeg = (string) config('studio.render.ffmpeg_bin', 'ffmpeg');
        $proc = new Process([$ffmpeg, '-version']);
        $proc->setTimeout(5);
        try {
            $proc->run();

            return $proc->isSuccessful();
        } catch (\Throwable) {
            return false;
        }
    }
}
