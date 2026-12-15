<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\CreditReason;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Mail\AdminDiagnosticMail;
use App\Models\AiModel;
use App\Models\Announcement;
use App\Models\Faq;
use App\Models\GenerationJob;
use App\Models\Project;
use App\Models\SiteSetting;
use App\Models\TopupOrder;
use App\Models\User;
use App\Services\Credits\CreditService;
use App\Services\Credits\TopupService;
use App\Services\Storage\GoogleOAuthSettingsService;
use App\Services\WaResponderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Pennant\Feature;
use Throwable;

final class AdminController extends Controller
{
    public function __construct(
        private readonly CreditService $creditService,
        private readonly TopupService $topupService,
        private readonly WaResponderService $waResponder,
        private readonly GoogleOAuthSettingsService $googleOAuthSettings,
        private readonly AdminMusicController $adminMusicController,
    ) {
    }

    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('q', ''));

        $usersQuery = User::query()->latest('id');
        if ($search !== '') {
            $usersQuery->where(function ($q) use ($search): void {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone_wa', 'like', "%{$search}%");
            });
        }

        return Inertia::render('Admin/Index', [
            'stats' => [
                'users_count' => User::query()->count(),
                'projects_count' => Project::query()->count(),
                'paid_topups_idr' => (int) TopupOrder::query()->where('status', 'paid')->sum('amount_idr'),
                'provider_errors_count' => GenerationJob::query()->whereIn('status', ['failed', 'refunded'])->count(),
            ],
            'users' => $usersQuery->limit(50)->get(['id', 'uuid', 'name', 'email', 'phone_wa', 'role', 'credit_balance', 'is_banned', 'banned_reason', 'created_at']),
            'orders' => TopupOrder::query()->with('user:id,name,email')->latest('id')->limit(30)->get(),
            'projects' => Project::query()->with('user:id,name,email')->latest('id')->limit(30)->get(['id', 'uuid', 'user_id', 'type', 'title', 'status', 'progress_pct', 'created_at']),
            'provider_errors' => GenerationJob::query()->with('user:id,email')->whereIn('status', ['failed', 'refunded'])->latest('id')->limit(30)->get(['id', 'uuid', 'user_id', 'type', 'provider', 'model_slug', 'status', 'error_code', 'error_message', 'created_at']),
            'models' => AiModel::query()->orderBy('kind')->orderBy('id')->get(),
            'faqs' => Faq::query()->orderBy('sort')->get(),
            'announcements' => Announcement::query()->orderByDesc('version')->get(),
            'pro_enabled' => Feature::active('pro-generation'),
            'gateway_status' => [
                'mail_host' => (string) config('mail.mailers.smtp.host', ''),
                'mail_from' => (string) config('mail.from.address', ''),
                'resend_configured' => ! empty(config('services.resend.key')) || ! empty(config('mail.mailers.smtp.password')),
                'wa_base_url' => (string) config('services.wa_responder.base_url', 'https://crm.waresponder.com/api/v1'),
                'wa_configured' => ! empty(config('services.wa_responder.token')),
                'wa_admin_phone' => (string) config('services.wa_responder.admin_phone', ''),
            ],
            'google_oauth' => $this->googleOAuthSettings->maskedStatus($request),
            'music_admin' => $this->adminMusicController->summaryPayload(),
        ]);
    }

    public function updateUser(Request $request, User $user): JsonResponse
    {
        /** @var array{name: string, email: string, phone_wa?: string|null, role: string, credit_balance?: int} $validated */
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:190', Rule::unique('users', 'email')->ignore($user->id)],
            'phone_wa' => ['nullable', 'string', 'max:25'],
            'role' => ['required', Rule::in(['user', 'admin'])],
            'credit_balance' => ['sometimes', 'integer', 'min:0', 'max:1000000'],
        ]);

        /** @var User $actor */
        $actor = $request->user();
        if ($user->id === $actor->id && $validated['role'] !== UserRole::Admin->value) {
            return response()->json([
                'message' => 'Anda tidak dapat menurunkan peran akun admin yang sedang Anda gunakan.',
            ], 422);
        }

        $rawPhone = isset($validated['phone_wa']) ? trim($validated['phone_wa']) : '';
        $normalizedPhone = $rawPhone !== '' ? WaResponderService::normalizePhoneNumber($rawPhone) : null;
        if ($rawPhone !== '' && strlen((string) $normalizedPhone) < 10) {
            return response()->json([
                'message' => 'Format nomor WhatsApp tidak valid.',
            ], 422);
        }

        DB::transaction(function () use ($user, $validated, $normalizedPhone, $actor): void {
            $user->forceFill([
                'name' => trim($validated['name']),
                'email' => strtolower(trim($validated['email'])),
                'phone_wa' => $normalizedPhone !== '' ? $normalizedPhone : null,
                'role' => UserRole::from($validated['role']),
            ])->save();

            if (array_key_exists('credit_balance', $validated)) {
                $targetBalance = (int) $validated['credit_balance'];
                $delta = $targetBalance - $user->credit_balance;
                if ($delta !== 0) {
                    $this->creditService->adjust(
                        user: $user,
                        delta: $delta,
                        reason: CreditReason::AdminAdjust,
                        actor: $actor,
                        note: 'Edit profil & saldo oleh admin',
                    );
                }
            }
        });

        return response()->json(['user' => $user->fresh()]);
    }

    public function destroyUser(Request $request, User $user): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($user->id === $actor->id) {
            return response()->json([
                'message' => 'Tidak dapat menghapus akun admin yang sedang Anda gunakan.',
            ], 422);
        }

        if ($user->isAdmin() && User::query()->where('role', UserRole::Admin->value)->count() <= 1) {
            return response()->json([
                'message' => 'Tidak dapat menghapus satu-satunya akun Admin tersisa.',
            ], 422);
        }

        DB::transaction(function () use ($user): void {
            DB::table('sessions')->where('user_id', $user->id)->delete();
            $user->apiKeys()->delete();
            $user->assets()->delete();
            $user->projects()->withTrashed()->forceDelete();
            $user->preferences()->delete();
            $user->delete();
        });

        return response()->json(['message' => 'Pengguna berhasil dihapus.']);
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

    public function waDeviceStatus(): JsonResponse
    {
        return response()->json($this->waResponder->getDeviceStatus());
    }

    public function testEmail(Request $request): JsonResponse
    {
        /** @var array{email: string, subject?: string|null, message?: string|null} $validated */
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:190'],
            'subject' => ['nullable', 'string', 'max:180'],
            'message' => ['nullable', 'string', 'max:2000'],
        ]);

        $subject = trim((string) ($validated['subject'] ?? '')) ?: 'Uji Coba Email Gateway (Resend) — Studio Produksi';
        $body = trim((string) ($validated['message'] ?? ''))
            ?: "Halo,\n\nIni adalah pesan uji coba dari Panel Admin Studio Produksi untuk memastikan pengiriman email melalui Resend berjalan normal.\n\nSalam,\nTim Studio Produksi";

        try {
            Mail::to($validated['email'])->send(new AdminDiagnosticMail($subject, $body));

            return response()->json([
                'message' => "Email uji coba berhasil dikirim ke {$validated['email']} via Resend.",
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'message' => 'Gagal mengirim email: '.$e->getMessage(),
            ], 502);
        }
    }

    public function testWa(Request $request): JsonResponse
    {
        /** @var array{phone: string, message?: string|null} $validated */
        $validated = $request->validate([
            'phone' => ['required', 'string', 'min:9', 'max:25'],
            'message' => ['nullable', 'string', 'max:2000'],
        ]);

        $message = trim((string) ($validated['message'] ?? ''))
            ?: "*Uji Coba WhatsApp Gateway — Studio Produksi*\n\nKoneksi gateway crm.waresponder.com telah aktif dan siap mengirim notifikasi otomatis.";

        $res = $this->waResponder->sendMessage($validated['phone'], $message);
        if (! $res['success']) {
            return response()->json([
                'message' => 'Gagal mengirim WhatsApp: '.($res['error'] ?? 'Kesalahan gateway'),
            ], 502);
        }

        return response()->json([
            'message' => ! empty($res['simulated'])
                ? 'Simulasi WA berhasil (WA_RESPONDER_TOKEN belum diisi).'
                : "Pesan WhatsApp uji coba berhasil dikirim ke {$validated['phone']}.",
            'result' => $res,
        ]);
    }

    public function saveGoogleOAuth(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'client_id' => ['required', 'string', 'min:10', 'max:255'],
            'client_secret' => ['nullable', 'string', 'max:255'],
            'redirect_uri' => ['nullable', 'url', 'max:255'],
            'drive_redirect_uri' => ['nullable', 'url', 'max:255'],
            'youtube_redirect_uri' => ['nullable', 'url', 'max:255'],
        ]);

        $existingStatus = $this->googleOAuthSettings->maskedStatus($request);
        $plainSecret = trim((string) ($validated['client_secret'] ?? ''));
        if ($plainSecret === '' && ! $existingStatus['has_secret']) {
            return response()->json([
                'message' => 'Google Client Secret wajib diisi untuk pengaturan awal.',
            ], 422);
        }

        $this->googleOAuthSettings->save(
            clientId: $validated['client_id'],
            plainSecret: $plainSecret !== '' ? $plainSecret : null,
            redirectUri: $validated['redirect_uri'] ?? null,
            driveRedirectUri: $validated['drive_redirect_uri'] ?? null,
            youtubeRedirectUri: $validated['youtube_redirect_uri'] ?? null,
        );

        return response()->json([
            'google_oauth' => $this->googleOAuthSettings->maskedStatus($request),
            'message' => 'Kredensial Google OAuth berhasil disimpan! Tombol Hubungkan Google Drive sekarang langsung aktif.',
        ]);
    }

    public function clearGoogleOAuth(Request $request): JsonResponse
    {
        $this->googleOAuthSettings->clear();

        return response()->json([
            'google_oauth' => $this->googleOAuthSettings->maskedStatus($request),
            'message' => 'Kredensial Google OAuth dari Panel Admin dihapus (kembali ke pengaturan .env).',
        ]);
    }

    public function createManualOrder(Request $request): JsonResponse
    {
        /** @var array{user_id: int, credits: int, amount_idr: int, mark_paid_now: bool, note?: string|null} $validated */
        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'credits' => ['required', 'integer', 'min:1', 'max:1000000'],
            'amount_idr' => ['required', 'integer', 'min:0', 'max:100000000'],
            'mark_paid_now' => ['required', 'boolean'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        /** @var User $targetUser */
        $targetUser = User::query()->findOrFail($validated['user_id']);
        /** @var User $admin */
        $admin = $request->user();

        $order = $this->topupService->createManualAdminOrder(
            user: $targetUser,
            admin: $admin,
            credits: (int) $validated['credits'],
            amountIdr: (int) $validated['amount_idr'],
            markPaidNow: (bool) $validated['mark_paid_now'],
            note: $validated['note'] ?? null,
        );

        return response()->json([
            'order' => $order,
            'user_credit_balance' => $targetUser->fresh()?->credit_balance ?? $targetUser->credit_balance,
            'paid_topups_idr' => (int) TopupOrder::query()->where('status', 'paid')->sum('amount_idr'),
            'message' => $validated['mark_paid_now']
                ? "Top-up manual {$order->credits} kredit (Rp ".number_format($order->amount_idr, 0, ',', '.').") untuk {$targetUser->email} berhasil dilunasi!"
                : "Order Midtrans kustom {$order->credits} kredit (Rp ".number_format($order->amount_idr, 0, ',', '.').") dibuat — link bayar siap dibuka.",
        ], 201);
    }

    public function approveManualOrder(Request $request, TopupOrder $order): JsonResponse
    {
        /** @var User $admin */
        $admin = $request->user();
        $validated = $request->validate([
            'payment_method' => ['nullable', 'string', 'max:24'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $updated = $this->topupService->approveManualOrder(
            order: $order,
            admin: $admin,
            paymentMethod: $validated['payment_method'] ?? 'manual_admin',
            note: $validated['note'] ?? null,
        );

        return response()->json([
            'order' => $updated,
            'user_credit_balance' => $updated->user?->credit_balance ?? 0,
            'paid_topups_idr' => (int) TopupOrder::query()->where('status', 'paid')->sum('amount_idr'),
            'message' => "Order {$updated->gateway_ref} (+{$updated->credits} kredit) ditandai Lunas dan saldo user sudah bertambah!",
        ]);
    }
}
