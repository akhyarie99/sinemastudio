<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\CreditReason;
use App\Http\Controllers\Controller;
use App\Models\AiModel;
use App\Models\Announcement;
use App\Models\Faq;
use App\Models\GenerationJob;
use App\Models\Project;
use App\Models\SiteSetting;
use App\Models\TopupOrder;
use App\Models\User;
use App\Services\Credits\CreditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Pennant\Feature;

final class AdminController extends Controller
{
    public function __construct(
        private readonly CreditService $creditService,
    ) {
    }

    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('q', ''));

        $usersQuery = User::query()->latest('id');
        if ($search !== '') {
            $usersQuery->where(function ($q) use ($search): void {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        return Inertia::render('Admin/Index', [
            'stats' => [
                'users_count' => User::query()->count(),
                'projects_count' => Project::query()->count(),
                'paid_topups_idr' => (int) TopupOrder::query()->where('status', 'paid')->sum('amount_idr'),
                'provider_errors_count' => GenerationJob::query()->whereIn('status', ['failed', 'refunded'])->count(),
            ],
            'users' => $usersQuery->limit(50)->get(['id', 'uuid', 'name', 'email', 'role', 'credit_balance', 'is_banned', 'banned_reason', 'created_at']),
            'orders' => TopupOrder::query()->with('user:id,name,email')->latest('id')->limit(30)->get(),
            'projects' => Project::query()->with('user:id,name,email')->latest('id')->limit(30)->get(['id', 'uuid', 'user_id', 'type', 'title', 'status', 'progress_pct', 'created_at']),
            'provider_errors' => GenerationJob::query()->with('user:id,email')->whereIn('status', ['failed', 'refunded'])->latest('id')->limit(30)->get(['id', 'uuid', 'user_id', 'type', 'provider', 'model_slug', 'status', 'error_code', 'error_message', 'created_at']),
            'models' => AiModel::query()->orderBy('kind')->orderBy('id')->get(),
            'faqs' => Faq::query()->orderBy('sort')->get(),
            'announcements' => Announcement::query()->orderByDesc('version')->get(),
            'pro_enabled' => Feature::active('pro-generation'),
        ]);
    }

    public function toggleBan(Request $request, User $user): JsonResponse
    {
        /** @var array{is_banned: bool, banned_reason?: string|null} $validated */
        $validated = $request->validate([
            'is_banned' => ['required', 'boolean'],
            'banned_reason' => ['nullable', 'string', 'max:255'],
        ]);

        $user->forceFill([
            'is_banned' => (bool) $validated['is_banned'],
            'banned_reason' => $validated['is_banned'] ? ($validated['banned_reason'] ?? 'Diblokir oleh admin') : null,
        ])->save();

        return response()->json(['user' => $user->fresh()]);
    }

    public function adjustCredits(Request $request, User $user): JsonResponse
    {
        /** @var array{delta: int, note?: string|null} $validated */
        $validated = $request->validate([
            'delta' => ['required', 'integer', 'not_in:0'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        /** @var User $admin */
        $admin = $request->user();
        $entry = $this->creditService->adjust(
            user: $user,
            delta: (int) $validated['delta'],
            reason: CreditReason::AdminAdjust,
            actor: $admin,
            note: $validated['note'] ?? 'Penyesuaian saldo manual oleh admin',
        );

        $freshUser = $user->fresh();

        return response()->json([
            'credit_balance' => $freshUser !== null ? $freshUser->credit_balance : $user->credit_balance,
            'ledger_entry' => $entry,
        ]);
    }

    public function toggleModel(AiModel $aiModel): JsonResponse
    {
        $aiModel->forceFill(['is_active' => ! $aiModel->is_active])->save();
        Cache::forget('api:catalog:v1');

        return response()->json(['model' => $aiModel]);
    }

    public function createAnnouncement(Request $request): JsonResponse
    {
        /** @var array{title: string, body_md: string} $validated */
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'body_md' => ['required', 'string', 'max:3000'],
        ]);

        $nextVersion = ((int) Announcement::query()->max('version')) + 1;
        $announcement = Announcement::query()->create([
            'version' => $nextVersion,
            'title' => $validated['title'],
            'body_md' => $validated['body_md'],
            'is_active' => true,
            'published_at' => now(),
        ]);

        Cache::forget('api:catalog:v1');

        return response()->json(['announcement' => $announcement], 201);
    }

    public function updateSetting(Request $request): JsonResponse
    {
        /** @var array{key: string, value: array<string, mixed>} $validated */
        $validated = $request->validate([
            'key' => ['required', 'string', 'max:80'],
            'value' => ['required', 'array'],
        ]);

        $setting = SiteSetting::setValue($validated['key'], $validated['value']);
        Cache::forget('api:catalog:v1');

        return response()->json(['setting' => $setting]);
    }

    public function toggleFeatureFlag(Request $request): JsonResponse
    {
        /** @var array{enabled: bool} $validated */
        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
        ]);

        SiteSetting::setValue('pro_generation_enabled', ['enabled' => (bool) $validated['enabled']]);
        Feature::purge('pro-generation');
        Feature::flushCache();

        return response()->json(['enabled' => (bool) $validated['enabled']]);
    }
}
