<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storage;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\User;
use App\Models\UserDriveConnection;
use App\Services\Storage\DriveArchiveService;
use App\Services\Storage\GoogleDriveService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider as SocialiteGoogleProvider;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirectResponse;

final class GoogleDriveController extends Controller
{
    public function __construct(
        private readonly GoogleDriveService $driveService,
        private readonly DriveArchiveService $archiveService,
    ) {
    }

    public function redirect(Request $request): SymfonyRedirectResponse
    {
        $clientId = (string) config('services.google.client_id');
        if ($clientId === '') {
            return redirect('/projects')->with('error', 'Kredensial Google OAuth (GOOGLE_CLIENT_ID) belum dikonfigurasi di server.');
        }

        $redirectUri = (string) (config('services.google.drive_redirect') ?: url('/auth/google-drive/callback'));

        /** @var SocialiteGoogleProvider $driver */
        $driver = Socialite::driver('google');

        return $driver
            ->redirectUrl($redirectUri)
            ->scopes([GoogleDriveService::SCOPE_DRIVE_FILE])
            ->with([
                'access_type' => 'offline',
                'prompt' => 'consent select_account',
                'include_granted_scopes' => 'true',
            ])
            ->redirect();
    }

    public function callback(Request $request): SymfonyRedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $redirectUri = (string) (config('services.google.drive_redirect') ?: url('/auth/google-drive/callback'));

        try {
            /** @var SocialiteGoogleProvider $driver */
            $driver = Socialite::driver('google');
            /** @var SocialiteUser $googleUser */
            $googleUser = $driver->redirectUrl($redirectUri)->user();
        } catch (\Throwable $e) {
            Log::warning('Google Drive OAuth callback failed: '.$e->getMessage());

            return redirect('/projects')->with('error', 'Gagal menghubungkan Google Drive. Silakan coba lagi.');
        }

        $refreshToken = trim((string) ($googleUser->refreshToken ?? ''));
        $accessToken = trim((string) ($googleUser->token ?? ''));
        $existing = $user->driveConnection;

        if ($refreshToken === '' && $existing !== null) {
            $refreshToken = $existing->decryptedRefreshToken();
        }

        if ($refreshToken === '') {
            return redirect('/projects')->with('error', 'Google tidak mengirim refresh token. Coba hubungkan ulang dan centang izin Drive.');
        }

        $newEmail = trim((string) ($googleUser->getEmail() ?: $user->email));
        $accountChanged = $existing !== null && strtolower((string) $existing->drive_email) !== strtolower($newEmail);

        $conn = UserDriveConnection::query()->updateOrCreate(
            ['user_id' => $user->id],
            [
                'drive_email' => $newEmail,
                'refresh_token_encrypted' => Crypt::encryptString($refreshToken),
                'access_token_encrypted' => $accessToken !== '' ? Crypt::encryptString($accessToken) : null,
                'token_expires_at' => $accessToken !== '' ? now()->addSeconds(max(60, (int) ($googleUser->expiresIn ?? 3600))) : null,
                'folder_id' => $accountChanged ? null : $existing?->folder_id,
                'auto_backup' => true,
                'retention_days' => $existing !== null ? $existing->retention_days : (int) config('studio.storage.drive_retention_days', 7),
                'last_error' => null,
            ],
        );

        try {
            if ($accessToken !== '' && empty($conn->folder_id)) {
                $folderId = $this->driveService->ensureFolder(
                    $accessToken,
                    (string) config('studio.storage.drive_root_folder', 'Studio Produksi Backup'),
                );
                $conn->forceFill(['folder_id' => $folderId])->save();
            }
        } catch (\Throwable $e) {
            Log::info('Google Drive root folder deferred: '.$e->getMessage());
        }

        return redirect('/projects')->with('success', 'Google Drive berhasil terhubung untuk backup & arsip otomatis!');
    }

    public function updateSettings(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $conn = $user->driveConnection;
        if ($conn === null) {
            return response()->json(['message' => 'Google Drive belum terhubung.'], 422);
        }

        /** @var array{auto_backup?: bool, retention_days?: int} $validated */
        $validated = $request->validate([
            'auto_backup' => ['sometimes', 'boolean'],
            'retention_days' => ['sometimes', Rule::in([0, 1, 7, 30, 60, 90])],
        ]);

        $conn->forceFill([
            'auto_backup' => $validated['auto_backup'] ?? $conn->auto_backup,
            'retention_days' => $validated['retention_days'] ?? $conn->retention_days,
        ])->save();

        return response()->json([
            'drive_connection' => $this->serializeConnection($conn->refresh()),
            'message' => 'Pengaturan backup Google Drive diperbarui.',
        ]);
    }

    public function backupNow(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $conn = $user->driveConnection;
        if ($conn === null) {
            return response()->json(['message' => 'Hubungkan Google Drive terlebih dahulu.'], 422);
        }

        $result = $this->archiveService->backupUserAssets($user);

        return response()->json([
            'result' => $result,
            'message' => "Backup selesai: {$result['uploaded']} file diunggah, {$result['failed']} gagal.",
        ]);
    }

    public function purgeNow(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $conn = $user->driveConnection;
        if ($conn === null) {
            return response()->json(['message' => 'Hubungkan Google Drive terlebih dahulu.'], 422);
        }

        $force = $request->boolean('force');
        $res = $this->archiveService->purgeExpiredLocalFiles($user, $force ? 0 : null);
        $freedMb = round($res['freed_bytes'] / (1024 * 1024), 2);
        $retention = $conn->retention_days !== null
            ? (int) $conn->retention_days
            : (int) config('studio.storage.drive_retention_days', 7);

        $freshUser = $user->fresh();

        $message = $res['purged'] > 0
            ? "Arsip VPS selesai: {$res['purged']} berkas dibersihkan ({$freedMb} MB bebas), salinan tetap aman di Google Drive."
            : ($force
                ? 'Tidak ada file lokal tersisa yang terverifikasi di Drive untuk dibersihkan.'
                : "0 berkas berumur > {$retention} hari (file terbaru masih disimpan di VPS). Jika semua sudah aman di Drive, klik '⚡ Kosongkan Sekarang'.");

        return response()->json([
            'result' => $res,
            'storage_used_bytes' => $freshUser !== null ? $freshUser->storage_used_bytes : $user->storage_used_bytes,
            'message' => $message,
        ]);
    }

    public function uploadSession(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $conn = $user->driveConnection;
        if ($conn === null) {
            return response()->json([
                'connected' => false,
                'message' => 'Google Drive belum terhubung. Buka halaman Proyek Saya lalu klik Hubungkan Google Drive.',
            ], 422);
        }

        $validated = $request->validate([
            'folder_name' => ['nullable', 'string', 'max:120'],
            'series_title' => ['nullable', 'string', 'max:120'],
        ]);

        try {
            $session = $this->driveService->ensureProjectFolderPath(
                $conn,
                $validated['folder_name'] ?? null,
                $validated['series_title'] ?? null,
            );
        } catch (\Throwable $e) {
            return response()->json([
                'connected' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'connected' => true,
            'drive_email' => $conn->drive_email,
            'access_token' => $session['access_token'],
            'folder_id' => $session['folder_id'],
            'folder_path' => $session['folder_path'],
        ]);
    }

    public function disconnect(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->driveConnection()->delete();

        return response()->json(['message' => 'Koneksi Google Drive diputuskan.']);
    }

    public function restoreAsset(Request $request, Asset $asset): JsonResponse
    {
        Gate::authorize('view', $asset);

        $ok = $this->archiveService->restoreAssetFromDrive($asset);
        if (! $ok) {
            return response()->json(['message' => 'Berkas tidak bisa dipulihkan dari Google Drive.'], 422);
        }

        return response()->json(['message' => 'Berkas berhasil dipulihkan sementara ke penyimpanan Studio.']);
    }

    /**
     * @return array<string, mixed>
     */
    public static function serializeConnection(?UserDriveConnection $conn): ?array
    {
        if ($conn === null) {
            return null;
        }

        return [
            'drive_email' => $conn->drive_email,
            'auto_backup' => $conn->auto_backup,
            'retention_days' => $conn->retention_days,
            'last_synced_at' => $conn->last_synced_at?->setTimezone((string) config('studio.timezone', 'Asia/Jakarta'))->format('d M Y, H:i').' WIB',
            'last_error' => $conn->last_error,
        ];
    }
}
