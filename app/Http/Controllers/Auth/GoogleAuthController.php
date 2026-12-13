<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserPreference;
use App\Services\Auth\DeviceSessionService;
use App\Services\Credits\CreditService;
use App\Services\Notification\RegistrationNotificationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirectResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

final class GoogleAuthController extends Controller
{
    public function __construct(
        private readonly CreditService $creditService,
        private readonly DeviceSessionService $deviceSessionService,
        private readonly RegistrationNotificationService $registrationNotification,
    ) {
    }

    public function redirect(): SymfonyRedirectResponse
    {
        return Socialite::driver('google')->redirect();
    }

    public function callback(Request $request): SymfonyResponse
    {
        try {
            /** @var SocialiteUser $googleUser */
            $googleUser = Socialite::driver('google')->user();
        } catch (\Throwable $e) {
            Log::warning('Google OAuth callback failed', ['exception' => $e::class, 'error' => $e->getMessage()]);

            return redirect()->route('home')->with('error', 'Gagal masuk dengan Google. Silakan coba lagi.');
        }

        $email = $googleUser->getEmail();
        $googleId = (string) $googleUser->getId();

        if (empty($email) || empty($googleId)) {
            return redirect()->route('home')->with('error', 'Akun Google tidak memiliki alamat email yang valid.');
        }

        $isNewUser = false;
        $user = DB::transaction(function () use ($googleUser, $email, $googleId, $request, &$isNewUser): User {
            $existing = User::query()
                ->where('google_id', $googleId)
                ->orWhere('email', $email)
                ->first();

            if ($existing !== null) {
                $existing->forceFill([
                    'google_id' => $googleId,
                    'name' => $googleUser->getName() ?: $existing->name,
                    'avatar_url' => $googleUser->getAvatar() ?: $existing->avatar_url,
                    'last_login_at' => now(),
                    'last_seen_ip' => $request->ip(),
                ])->save();

                UserPreference::query()->firstOrCreate(['user_id' => $existing->id]);

                return $existing;
            }

            $isNewUser = true;
            $created = User::query()->create([
                'uuid' => (string) Str::uuid(),
                'google_id' => $googleId,
                'name' => $googleUser->getName() ?: Str::before($email, '@'),
                'email' => $email,
                'avatar_url' => $googleUser->getAvatar(),
                'role' => UserRole::User,
                'credit_balance' => 0,
                'locale' => 'id',
                'email_verified_at' => now(),
                'last_login_at' => now(),
                'last_seen_ip' => $request->ip(),
            ]);

            UserPreference::query()->create(['user_id' => $created->id]);
            $this->creditService->grantSignupBonus($created);

            return $created->refresh();
        });

        if ($user->is_banned) {
            return Inertia::render('Auth/Banned', [
                'reason' => $user->banned_reason,
            ])->toResponse($request)->setStatusCode(403);
        }

        Auth::login($user, true);
        $request->session()->regenerate();
        $this->deviceSessionService->register($user, $request->session()->getId());

        if ($isNewUser) {
            $this->registrationNotification->notifyNewRegistration($user);
        }

        return redirect()->intended(route('dashboard'));
    }

    public function logout(Request $request): RedirectResponse
    {
        $user = $request->user();
        if ($user instanceof User) {
            $this->deviceSessionService->remove($user, $request->session()->getId());
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home');
    }

    public function demoLogin(Request $request): RedirectResponse
    {
        abort_unless(app()->environment('local') && config('app.debug'), 404);

        $validated = $request->validate([
            'email' => ['required', 'email'],
        ]);

        $allowedEmails = [
            'budi.santoso@contoh.test',
            'rina.wulandari@contoh.test',
            'admin@sinemastudio.test',
        ];

        $email = (string) $validated['email'];
        abort_unless(in_array($email, $allowedEmails, true), 403);

        $user = User::query()->where('email', $email)->first();
        if (! $user instanceof User) {
            return redirect()->route('home')->with('error', 'Akun demo belum tersedia. Jalankan php artisan db:seed --class=DemoSeeder.');
        }

        Auth::login($user, true);
        $request->session()->regenerate();
        $this->deviceSessionService->register($user, $request->session()->getId());

        return redirect()->route('dashboard');
    }
}
