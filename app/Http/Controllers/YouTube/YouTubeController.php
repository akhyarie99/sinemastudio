<?php

declare(strict_types=1);

namespace App\Http\Controllers\YouTube;

use App\Http\Controllers\Controller;
use App\Jobs\UploadToYouTubeJob;
use App\Models\Asset;
use App\Models\ContentScheduleItem;
use App\Models\MusicAlbum;
use App\Models\MusicAlbumTrack;
use App\Models\MusicLoopJob;
use App\Models\User;
use App\Models\UserYoutubeOauthConfig;
use App\Models\YoutubeChannel;
use App\Models\YoutubePublishJob;
use App\Services\Storage\GoogleOAuthSettingsService;
use App\Services\Studio\AssetService;
use App\Services\YouTube\YouTubeApiService;
use App\Services\YouTube\YouTubeDispatcherService;
use App\Services\YouTube\YouTubeSchedulerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider as SocialiteGoogleProvider;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirectResponse;
use Throwable;

final class YouTubeController extends Controller
{
    public function __construct(
        private readonly YouTubeApiService $ytApi,
        private readonly YouTubeSchedulerService $scheduler,
        private readonly YouTubeDispatcherService $dispatcher,
        private readonly AssetService $assetService,
    ) {
    }

    public function index(Request $request): Response
    {
        GoogleOAuthSettingsService::applyConfig();

        /** @var User $user */
        $user = $request->user();
        $redirectUri = $this->resolveRedirectUri($request);

        return Inertia::render('YouTube/Index', [
            'is_admin' => $user->isAdmin(),
            'oauth_configured' => trim((string) config('services.google.client_id', '')) !== ''
                && trim((string) config('services.google.client_secret', '')) !== '',
            'youtube_redirect_uri' => $redirectUri,
            'custom_oauth' => $this->serializeCustomOauth($user),
            'channels' => $this->serializeChannels($user),
            'jobs' => $this->serializeJobs($user),
            'ready_sources' => $this->gatherReadySources($user),
        ]);
    }

    public function redirect(Request $request): SymfonyRedirectResponse
    {
        GoogleOAuthSettingsService::applyConfig();

        /** @var User $user */
        $user = $request->user();
        $mode = trim((string) $request->query('mode', 'platform')) === 'custom' ? 'custom' : 'platform';
        $customCfg = $mode === 'custom' ? $user->youtubeOauthConfig : null;

        if ($mode === 'custom' && $customCfg === null) {
            return redirect('/youtube')->with('error', 'Simpan Client ID & Secret Google Cloud pribadi Anda terlebih dahulu.');
        }

        $clientId = $mode === 'custom' && $customCfg !== null
            ? trim($customCfg->client_id)
            : trim((string) config('services.google.client_id', ''));
        $clientSecret = $mode === 'custom' && $customCfg !== null
            ? $customCfg->decryptedClientSecret()
            : trim((string) config('services.google.client_secret', ''));

        if ($clientId === '' || $clientSecret === '') {
            return redirect('/youtube')->with('error', 'Kredensial Google OAuth belum diatur.');
        }

        $categoryHint = trim((string) $request->query('category', 'umum'));
        if (in_array($categoryHint, ['cerita', 'musik', 'murotal', 'edukasi', 'iklan', 'umum'], true)) {
            $request->session()->put('youtube_connect_category', $categoryHint);
        }
        $request->session()->put('youtube_oauth_mode', $mode);

        $redirectUri = $this->resolveRedirectUri($request);

        /** @var SocialiteGoogleProvider $driver */
        $driver = Socialite::buildProvider(SocialiteGoogleProvider::class, [
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'redirect' => $redirectUri,
        ]);

        return $driver
            ->scopes(YouTubeApiService::oauthScopes())
            ->with([
                'access_type' => 'offline',
                'prompt' => 'consent select_account',
                'include_granted_scopes' => 'true',
            ])
            ->redirect();
    }

    public function createConnectLink(Request $request): JsonResponse
    {
        GoogleOAuthSettingsService::applyConfig();

        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'category' => ['nullable', Rule::in(['cerita', 'musik', 'murotal', 'edukasi', 'iklan', 'umum'])],
            'mode' => ['nullable', Rule::in(['platform', 'custom'])],
        ]);

        $category = (string) ($validated['category'] ?? 'umum');
        $mode = (string) ($validated['mode'] ?? 'platform');

        if ($mode === 'custom' && $user->youtubeOauthConfig === null) {
            return response()->json(['message' => 'Simpan API Pribadi terlebih dahulu sebelum membuat link mode custom.'], 422);
        }

        $token = Str::random(48);
        Cache::put("yt_link:{$token}", [
            'user_id' => $user->id,
            'category' => $category,
            'mode' => $mode,
        ], now()->addMinutes(20));

        return response()->json([
            'url' => url("/youtube/link-connect/{$token}"),
            'expires_in_minutes' => 20,
            'message' => 'Link otorisasi berhasil dibuat (berlaku 20 menit). Buka atau paste link ini di profil/browser yang login ke channel YouTube tujuan.',
        ]);
    }

    public function linkConnect(Request $request, string $token): SymfonyRedirectResponse|Response
    {
        GoogleOAuthSettingsService::applyConfig();

        $linkData = Cache::get("yt_link:{$token}");
        if (! is_array($linkData) || empty($linkData['user_id'])) {
            return Inertia::render('YouTube/LinkResult', [
                'ok' => false,
                'title' => 'Link Otorisasi Kedaluwarsa',
                'message' => 'Link otorisasi sudah kedaluwarsa atau sudah digunakan. Buat link baru dari halaman YouTube di browser utama Anda.',
            ]);
        }

        $targetUser = User::query()->find((int) $linkData['user_id']);
        if ($targetUser === null) {
            return Inertia::render('YouTube/LinkResult', [
                'ok' => false,
                'title' => 'Akun Tidak Ditemukan',
                'message' => 'Akun target tidak valid.',
            ]);
        }

        $mode = (string) ($linkData['mode'] ?? 'platform') === 'custom' ? 'custom' : 'platform';
        $category = (string) ($linkData['category'] ?? 'umum');
        $customCfg = $mode === 'custom' ? $targetUser->youtubeOauthConfig : null;

        $clientId = $mode === 'custom' && $customCfg !== null
            ? trim($customCfg->client_id)
            : trim((string) config('services.google.client_id', ''));
        $clientSecret = $mode === 'custom' && $customCfg !== null
            ? $customCfg->decryptedClientSecret()
            : trim((string) config('services.google.client_secret', ''));

        if ($clientId === '' || $clientSecret === '') {
            return Inertia::render('YouTube/LinkResult', [
                'ok' => false,
                'title' => 'Google OAuth Belum Dikonfigurasi',
                'message' => 'Kredensial Google OAuth belum tersedia.',
            ]);
        }

        $crossState = 'ytx_'.Str::random(48);
        Cache::put("yt_cross_state:{$crossState}", [
            'user_id' => $targetUser->id,
            'category' => $category,
            'mode' => $mode,
            'link_token' => $token,
        ], now()->addMinutes(20));

        $redirectUri = $this->resolveRedirectUri($request);

        /** @var SocialiteGoogleProvider $driver */
        $driver = Socialite::buildProvider(SocialiteGoogleProvider::class, [
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'redirect' => $redirectUri,
        ]);

        return $driver
            ->stateless()
            ->scopes(YouTubeApiService::oauthScopes())
            ->with([
                'state' => $crossState,
                'access_type' => 'offline',
                'prompt' => 'consent select_account',
                'include_granted_scopes' => 'true',
            ])
            ->redirect();
    }

    public function callback(Request $request): SymfonyRedirectResponse|Response
    {
        GoogleOAuthSettingsService::applyConfig();

        $stateParam = trim((string) $request->query('state', ''));
        $isCrossBrowser = str_starts_with($stateParam, 'ytx_');
        $redirectUri = $this->resolveRedirectUri($request);

        if ($isCrossBrowser) {
            $crossData = Cache::pull("yt_cross_state:{$stateParam}");
            $targetUser = is_array($crossData) && ! empty($crossData['user_id'])
                ? User::query()->find((int) $crossData['user_id'])
                : null;

            if ($targetUser === null || ! is_array($crossData)) {
                return Inertia::render('YouTube/LinkResult', [
                    'ok' => false,
                    'title' => 'Sesi Otorisasi Tidak Valid',
                    'message' => 'State otorisasi sudah kedaluwarsa atau sudah terpakai. Silakan salin link baru dari halaman YouTube di browser utama.',
                ]);
            }

            $categoryHint = (string) ($crossData['category'] ?? 'umum');
            $mode = (string) ($crossData['mode'] ?? 'platform');
            $linkToken = (string) ($crossData['link_token'] ?? '');
            $customCfg = $mode === 'custom' ? $targetUser->youtubeOauthConfig : null;

            $clientId = $mode === 'custom' && $customCfg !== null
                ? trim($customCfg->client_id)
                : trim((string) config('services.google.client_id', ''));
            $clientSecret = $mode === 'custom' && $customCfg !== null
                ? $customCfg->decryptedClientSecret()
                : trim((string) config('services.google.client_secret', ''));

            try {
                /** @var SocialiteGoogleProvider $driver */
                $driver = Socialite::buildProvider(SocialiteGoogleProvider::class, [
                    'client_id' => $clientId,
                    'client_secret' => $clientSecret,
                    'redirect' => $redirectUri,
                ]);
                /** @var SocialiteUser $googleUser */
                $googleUser = $driver->stateless()->user();
            } catch (Throwable $e) {
                Log::warning('YouTube cross-browser OAuth callback failed: '.$e->getMessage());

                return Inertia::render('YouTube/LinkResult', [
                    'ok' => false,
                    'title' => 'Gagal Menghubungkan Google YouTube',
                    'message' => $e->getMessage(),
                ]);
            }

            $res = $this->persistConnectedGoogleUser($targetUser, $googleUser, $categoryHint, $mode, $customCfg);
            if (! $res['ok']) {
                return Inertia::render('YouTube/LinkResult', [
                    'ok' => false,
                    'title' => 'Gagal Menambahkan Channel',
                    'message' => $res['message'],
                ]);
            }

            if ($linkToken !== '') {
                Cache::forget("yt_link:{$linkToken}");
            }

            return Inertia::render('YouTube/LinkResult', [
                'ok' => true,
                'title' => 'Channel YouTube Berhasil Terhubung!',
                'message' => $res['message'],
                'target_email' => $targetUser->email,
                'channels' => $res['titles'],
            ]);
        }

        /** @var User|null $user */
        $user = $request->user();
        if ($user === null) {
            return redirect('/')->with('error', 'Silakan login terlebih dahulu sebelum menghubungkan channel YouTube.');
        }

        $categoryHint = (string) $request->session()->pull('youtube_connect_category', 'umum');
        $mode = (string) $request->session()->pull('youtube_oauth_mode', 'platform');
        $customCfg = $mode === 'custom' ? $user->youtubeOauthConfig : null;

        $clientId = $mode === 'custom' && $customCfg !== null
            ? trim($customCfg->client_id)
            : trim((string) config('services.google.client_id', ''));
        $clientSecret = $mode === 'custom' && $customCfg !== null
            ? $customCfg->decryptedClientSecret()
            : trim((string) config('services.google.client_secret', ''));

        try {
            /** @var SocialiteGoogleProvider $driver */
            $driver = Socialite::buildProvider(SocialiteGoogleProvider::class, [
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
                'redirect' => $redirectUri,
            ]);
            /** @var SocialiteUser $googleUser */
            $googleUser = $driver->user();
        } catch (Throwable $e) {
            Log::warning('YouTube OAuth callback failed: '.$e->getMessage());

            return redirect('/youtube')->with('error', 'Gagal menghubungkan akun Google YouTube: '.$e->getMessage());
        }

        $res = $this->persistConnectedGoogleUser($user, $googleUser, $categoryHint, $mode, $customCfg);

        return redirect('/youtube')->with($res['ok'] ? 'success' : 'error', $res['message']);
    }

    /**
     * @return array{ok: bool, message: string, titles: list<string>}
     */
    private function persistConnectedGoogleUser(
        User $user,
        SocialiteUser $googleUser,
        string $categoryHint,
        string $mode,
        ?UserYoutubeOauthConfig $customCfg,
    ): array {
        $refreshToken = trim((string) ($googleUser->refreshToken ?? ''));
        $accessToken = trim((string) ($googleUser->token ?? ''));
        $email = trim((string) ($googleUser->getEmail() ?: $user->email));

        if ($accessToken === '') {
            return ['ok' => false, 'message' => 'Google tidak memberikan access token. Coba hubungkan ulang.', 'titles' => []];
        }

        try {
            $fetchedChannels = $this->ytApi->fetchMyChannels($accessToken);
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage(), 'titles' => []];
        }

        if ($fetchedChannels === []) {
            return ['ok' => false, 'message' => "Akun {$email} belum memiliki Channel YouTube. Buat channel YouTube terlebih dahulu di YouTube Studio, lalu hubungkan kembali.", 'titles' => []];
        }

        $countSaved = 0;
        $titles = [];
        foreach ($fetchedChannels as $ch) {
            $existing = YoutubeChannel::query()
                ->where('user_id', $user->id)
                ->where('channel_id', $ch['channel_id'])
                ->first();

            $effectiveRefresh = $refreshToken !== '' ? $refreshToken : ($existing?->decryptedRefreshToken() ?? '');
            if ($effectiveRefresh === '') {
                continue;
            }

            $defaultCatId = match ($categoryHint) {
                'musik', 'murotal' => '10',
                'edukasi' => '27',
                default => '24',
            };

            YoutubeChannel::query()->updateOrCreate(
                [
                    'user_id' => $user->id,
                    'channel_id' => $ch['channel_id'],
                ],
                [
                    'channel_title' => $ch['title'],
                    'channel_handle' => $ch['handle'],
                    'thumbnail_url' => $ch['thumbnail_url'],
                    'google_email' => $email,
                    'category_tag' => $existing ? $existing->category_tag : $categoryHint,
                    'oauth_source' => $mode === 'custom' && $customCfg !== null ? 'custom' : 'platform',
                    'custom_client_id' => $mode === 'custom' && $customCfg !== null ? $customCfg->client_id : null,
                    'custom_client_secret_encrypted' => $mode === 'custom' && $customCfg !== null ? $customCfg->client_secret_encrypted : null,
                    'default_category_id' => $existing ? $existing->default_category_id : $defaultCatId,
                    'refresh_token_encrypted' => Crypt::encryptString($effectiveRefresh),
                    'access_token_encrypted' => Crypt::encryptString($accessToken),
                    'token_expires_at' => now()->addSeconds(max(60, (int) ($googleUser->expiresIn ?? 3600))),
                    'last_error' => null,
                ],
            );
            $countSaved++;
            $titles[] = $ch['title'];
        }

        if ($countSaved === 0) {
            return ['ok' => false, 'message' => 'Google tidak mengirim refresh token. Centang semua izin akses YouTube saat konfirmasi OAuth.', 'titles' => []];
        }

        return ['ok' => true, 'message' => "Berhasil menghubungkan {$countSaved} channel YouTube dari {$email}!", 'titles' => $titles];
    }

    public function saveCustomOauth(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'client_id' => ['required', 'string', 'min:12', 'max:255'],
            'client_secret' => ['nullable', 'string', 'max:255'],
            'label' => ['nullable', 'string', 'max:100'],
        ]);

        $existing = $user->youtubeOauthConfig;
        $plainSecret = trim((string) ($validated['client_secret'] ?? ''));

        if ($plainSecret === '' && $existing === null) {
            return response()->json([
                'message' => 'Client Secret Google wajib diisi saat pengaturan awal.',
            ], 422);
        }

        $encSecret = $plainSecret !== ''
            ? Crypt::encryptString($plainSecret)
            : $existing->client_secret_encrypted;

        UserYoutubeOauthConfig::query()->updateOrCreate(
            ['user_id' => $user->id],
            [
                'client_id' => trim($validated['client_id']),
                'client_secret_encrypted' => $encSecret,
                'label' => trim((string) ($validated['label'] ?? '')) ?: 'API Pribadi Saya',
            ],
        );

        return response()->json([
            'custom_oauth' => $this->serializeCustomOauth($user->fresh()),
            'message' => 'Kredensial Google Cloud pribadi tersimpan! Sekarang klik Hubungkan via API Pribadi.',
        ]);
    }

    public function clearCustomOauth(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        UserYoutubeOauthConfig::query()->where('user_id', $user->id)->delete();

        return response()->json([
            'custom_oauth' => $this->serializeCustomOauth($user->fresh()),
            'message' => 'OAuth pribadi dihapus. Koneksi baru otomatis memakai OAuth bawaan platform.',
        ]);
    }

    public function listChannels(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'channels' => $this->serializeChannels($user),
        ]);
    }

    public function updateChannel(Request $request, YoutubeChannel $channel): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeOwner($user, $channel->user_id);

        /** @var array{
         *   category_tag?: string,
         *   default_privacy?: string,
         *   default_category_id?: string,
         *   daily_upload_limit?: int,
         *   min_gap_minutes?: int
         * } $validated
         */
        $validated = $request->validate([
            'category_tag' => ['nullable', 'string', 'max:40'],
            'default_privacy' => ['nullable', Rule::in(['private', 'unlisted', 'public'])],
            'default_category_id' => ['nullable', 'string', 'max:10'],
            'daily_upload_limit' => ['nullable', 'integer', 'min:1', 'max:20'],
            'min_gap_minutes' => ['nullable', 'integer', 'min:15', 'max:1440'],
        ]);

        $channel->forceFill([
            'category_tag' => $validated['category_tag'] ?? $channel->category_tag,
            'default_privacy' => $validated['default_privacy'] ?? $channel->default_privacy,
            'default_category_id' => $validated['default_category_id'] ?? $channel->default_category_id,
            'daily_upload_limit' => $validated['daily_upload_limit'] ?? $channel->daily_upload_limit,
            'min_gap_minutes' => $validated['min_gap_minutes'] ?? $channel->min_gap_minutes,
        ])->save();

        return response()->json([
            'channels' => $this->serializeChannels($user),
            'message' => "Pengaturan channel {$channel->channel_title} diperbarui.",
        ]);
    }

    public function disconnectChannel(Request $request, YoutubeChannel $channel): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeOwner($user, $channel->user_id);

        $title = $channel->channel_title;
        $channel->delete();

        return response()->json([
            'channels' => $this->serializeChannels($user),
            'jobs' => $this->serializeJobs($user),
            'message' => "Channel {$title} berhasil diputuskan.",
        ]);
    }

    public function listJobs(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'jobs' => $this->serializeJobs($user),
            'ready_sources' => $this->gatherReadySources($user),
        ]);
    }

    public function queueAlbum(Request $request, MusicAlbum $album): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeOwner($user, $album->user_id);

        $validated = $request->validate([
            'channel_uuids' => ['required', 'array', 'min:1', 'max:20'],
            'channel_uuids.*' => ['required', 'uuid'],
            'include_full_album' => ['boolean'],
            'include_tracks' => ['boolean'],
            'start_at' => ['nullable', 'date'],
            'interval_hours' => ['integer', 'min:1', 'max:168'],
            'jitter_minutes' => ['integer', 'min:0', 'max:180'],
            'per_channel_chunk' => ['integer', 'min:1', 'max:10'],
            'privacy_status' => [Rule::in(['private', 'unlisted', 'public'])],
            'create_playlist' => ['boolean'],
            'playlist_title' => ['nullable', 'string', 'max:140'],
            'dispatch_now' => ['boolean'],
        ]);

        $channelMap = YoutubeChannel::query()
            ->where('user_id', $user->id)
            ->whereIn('uuid', $validated['channel_uuids'])
            ->get()
            ->keyBy('uuid');

        $channels = collect($validated['channel_uuids'])
            ->map(fn (string $uuid) => $channelMap->get($uuid))
            ->filter()
            ->values()
            ->all();

        if ($channels === []) {
            return response()->json(['message' => 'Channel YouTube tidak ditemukan.'], 422);
        }

        if (count($channels) === 1) {
            $album->forceFill(['youtube_channel_id' => $channels[0]->id])->save();
        }

        $jobs = $this->scheduler->enqueueFromAlbumBatch($user, $album, $channels, $validated);
        if (! empty($validated['dispatch_now'])) {
            $this->dispatcher->dispatchDue($user->id);
        }

        return response()->json([
            'created_count' => count($jobs),
            'jobs' => $this->serializeJobs($user),
            'ready_sources' => $this->gatherReadySources($user),
            'message' => count($jobs).' video album/track berhasil masuk jadwal upload YouTube!',
        ], 201);
    }

    public function queueTrack(Request $request, MusicAlbumTrack $track): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $track->loadMissing(['album', 'renderedClipAsset', 'thumbnailAsset']);
        $this->authorizeOwner($user, $track->album->user_id);

        if ($track->renderedClipAsset === null) {
            return response()->json(['message' => 'Single MV MP4 untuk track ini belum dirender.'], 422);
        }

        if ($this->assetAlreadyActiveInYoutube($user, $track->renderedClipAsset->id)) {
            return response()->json(['message' => 'Video ini sudah ada di antrean atau sudah pernah di-upload ke YouTube. Hapus riwayat upload terlebih dahulu jika ingin upload ulang.'], 422);
        }

        $validated = $request->validate([
            'channel_uuid' => ['required', 'uuid'],
            'title' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:5000'],
            'tags' => ['nullable', 'array', 'max:20'],
            'tags.*' => ['string', 'max:35'],
            'privacy_status' => ['nullable', Rule::in(['private', 'unlisted', 'public'])],
            'publish_at' => ['nullable', 'date'],
            'jitter_minutes' => ['nullable', 'integer', 'min:0', 'max:120'],
            'playlist_title' => ['nullable', 'string', 'max:140'],
            'dispatch_now' => ['boolean'],
        ]);

        $channel = YoutubeChannel::query()
            ->where('user_id', $user->id)
            ->where('uuid', $validated['channel_uuid'])
            ->firstOrFail();

        $album = $track->album;
        $seo = is_array($track->seo_package) ? $track->seo_package : [];
        $tags = is_array($seo['tags'] ?? null) ? $seo['tags'] : [$album->genre, 'MusicVideo'];

        $job = $this->scheduler->enqueueManualAsset($user, $track->renderedClipAsset, $channel, [
            'title' => $validated['title'] ?? ($seo['titles'][0] ?? "{$track->title} - {$album->title}"),
            'description' => $validated['description'] ?? ($seo['description'] ?? ($track->lyrics ?: $album->theme_idea)),
            'tags' => $tags,
            'category_id' => '10',
            'default_language' => $album->language_code ?: 'id',
            'privacy_status' => $validated['privacy_status'] ?? $channel->default_privacy,
            'publish_at' => $validated['publish_at'] ?? null,
            'jitter_minutes' => (int) ($validated['jitter_minutes'] ?? 15),
            'playlist_title' => $validated['playlist_title'] ?? $album->title,
            'thumbnail_asset_uuid' => ($track->thumbnailAsset ?: $album->thumbnailAsset)?->uuid,
        ]);

        $job->forceFill([
            'source_type' => 'music_track',
            'source_id' => $track->id,
        ])->save();

        if (! empty($validated['dispatch_now']) || empty($validated['publish_at'])) {
            $this->dispatcher->dispatchDue($user->id);
        }

        return response()->json([
            'jobs' => $this->serializeJobs($user),
            'ready_sources' => $this->gatherReadySources($user),
            'message' => "Single MV \"{$track->title}\" dijadwalkan ke {$channel->channel_title}.",
        ], 201);
    }

    public function queueAutopilotItem(Request $request, ContentScheduleItem $item): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeOwner($user, $item->user_id);

        $validated = $request->validate([
            'channel_uuid' => ['required', 'uuid'],
            'title' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:5000'],
            'tags' => ['nullable', 'array', 'max:20'],
            'tags.*' => ['string', 'max:35'],
            'privacy_status' => ['nullable', Rule::in(['private', 'unlisted', 'public'])],
            'category_id' => ['nullable', 'string', 'max:10'],
            'publish_at' => ['nullable', 'date'],
            'jitter_minutes' => ['nullable', 'integer', 'min:0', 'max:120'],
            'playlist_title' => ['nullable', 'string', 'max:140'],
            'dispatch_now' => ['boolean'],
        ]);

        $channel = YoutubeChannel::query()
            ->where('user_id', $user->id)
            ->where('uuid', $validated['channel_uuid'])
            ->firstOrFail();

        if ($item->output_asset_id !== null && $this->assetAlreadyActiveInYoutube($user, (int) $item->output_asset_id)) {
            return response()->json(['message' => 'Video Autopilot ini sudah masuk antrean atau sudah ter-upload ke YouTube.'], 422);
        }

        $job = $this->scheduler->enqueueAutopilotItemManual($user, $item, $channel, $validated);
        if (! empty($validated['dispatch_now']) || empty($validated['publish_at'])) {
            $this->dispatcher->dispatchDue($user->id);
        }

        return response()->json([
            'job_uuid' => $job->uuid,
            'jobs' => $this->serializeJobs($user),
            'ready_sources' => $this->gatherReadySources($user),
            'message' => "Video Autopilot dijadwalkan ke channel {$channel->channel_title}.",
        ], 201);
    }

    public function queueLoopJob(Request $request, MusicLoopJob $loopJob): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeOwner($user, $loopJob->user_id);

        $validated = $request->validate([
            'channel_uuid' => ['required', 'uuid'],
            'title' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:5000'],
            'tags' => ['nullable', 'array', 'max:20'],
            'tags.*' => ['string', 'max:35'],
            'privacy_status' => ['nullable', Rule::in(['private', 'unlisted', 'public'])],
            'publish_at' => ['nullable', 'date'],
            'jitter_minutes' => ['nullable', 'integer', 'min:0', 'max:120'],
            'playlist_title' => ['nullable', 'string', 'max:140'],
            'dispatch_now' => ['boolean'],
        ]);

        $channel = YoutubeChannel::query()
            ->where('user_id', $user->id)
            ->where('uuid', $validated['channel_uuid'])
            ->firstOrFail();

        if ($loopJob->output_asset_id !== null && $this->assetAlreadyActiveInYoutube($user, (int) $loopJob->output_asset_id)) {
            return response()->json(['message' => 'Video Looping ini sudah masuk antrean atau sudah ter-upload ke YouTube. Hapus riwayat di menu 📺 YouTube jika ingin upload ulang.'], 422);
        }

        $this->scheduler->enqueueFromLoopJob($user, $loopJob, $channel, $validated);
        if (! empty($validated['dispatch_now']) || empty($validated['publish_at'])) {
            $this->dispatcher->dispatchDue($user->id);
        }

        return response()->json([
            'jobs' => $this->serializeJobs($user),
            'ready_sources' => $this->gatherReadySources($user),
            'message' => "Video Looping Relaksasi dijadwalkan ke channel {$channel->channel_title}.",
        ], 201);
    }

    public function queueAsset(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'asset_uuid' => ['required', 'uuid'],
            'channel_uuid' => ['required', 'uuid'],
            'title' => ['nullable', 'string', 'min:2', 'max:100'],
            'description' => ['nullable', 'string', 'max:5000'],
            'tags' => ['nullable', 'array', 'max:20'],
            'tags.*' => ['string', 'max:35'],
            'category_id' => ['nullable', 'string', 'max:10'],
            'privacy_status' => ['nullable', Rule::in(['private', 'unlisted', 'public'])],
            'publish_at' => ['nullable', 'date'],
            'jitter_minutes' => ['nullable', 'integer', 'min:0', 'max:120'],
            'playlist_title' => ['nullable', 'string', 'max:140'],
            'thumbnail_asset_uuid' => ['nullable', 'uuid'],
            'dispatch_now' => ['boolean'],
        ]);

        $videoAsset = Asset::query()
            ->where('user_id', $user->id)
            ->where('uuid', $validated['asset_uuid'])
            ->firstOrFail();

        if ($this->assetAlreadyActiveInYoutube($user, $videoAsset->id)) {
            return response()->json(['message' => 'Video ini sudah pernah di-upload atau sedang dalam antrean YouTube. Hapus riwayat upload jika ingin upload ulang.'], 422);
        }

        $channel = YoutubeChannel::query()
            ->where('user_id', $user->id)
            ->where('uuid', $validated['channel_uuid'])
            ->firstOrFail();

        if (empty(trim((string) ($validated['title'] ?? '')))) {
            $bundlePreview = $this->scheduler->resolveAssetSeoBundle($user, $videoAsset, allowAi: false);
            $validated['title'] = $bundlePreview['title'] ?: $this->resolveHumanAssetTitle($user, $videoAsset);
        }

        $job = $this->scheduler->enqueueManualAsset($user, $videoAsset, $channel, $validated);
        if (! empty($validated['dispatch_now']) || empty($validated['publish_at'])) {
            $this->dispatcher->dispatchDue($user->id);
        }

        return response()->json([
            'jobs' => $this->serializeJobs($user),
            'ready_sources' => $this->gatherReadySources($user),
            'message' => "Video dijadwalkan ke {$channel->channel_title}.",
        ], 201);
    }

    public function dispatchNow(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $count = $this->dispatcher->dispatchDue($user->id);

        return response()->json([
            'dispatched' => $count,
            'jobs' => $this->serializeJobs($user),
            'message' => $count > 0
                ? "{$count} antrean upload mulai dijalankan di background."
                : 'Belum ada antrean upload yang jatuh tempo (atau limit harian channel sudah tercapai).',
        ]);
    }

    public function suggestSeo(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'asset_uuid' => ['required', 'uuid'],
        ]);

        $asset = Asset::query()
            ->where('user_id', $user->id)
            ->where('uuid', $validated['asset_uuid'])
            ->firstOrFail();

        $bundle = $this->scheduler->resolveAssetSeoBundle($user, $asset, allowAi: true);

        return response()->json([
            'seo' => [
                'title' => $bundle['title'],
                'description' => $bundle['description'],
                'tags' => $bundle['tags'],
                'playlist_title' => $bundle['playlist_title'],
                'category_id' => $bundle['category_id'],
            ],
            'ready_sources' => $this->gatherReadySources($user),
            'message' => 'Judul, deskripsi, dan tag SEO berhasil disiapkan otomatis!',
        ]);
    }

    public function retryJob(Request $request, YoutubePublishJob $job): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeOwner($user, $job->user_id);

        if ($job->status === 'completed') {
            return response()->json(['message' => 'Video sudah berhasil di-upload ke YouTube.'], 422);
        }

        $job->forceFill([
            'status' => 'uploading',
            'progress' => 2,
            'error_message' => null,
            'upload_trigger_at' => now(),
        ])->save();

        UploadToYouTubeJob::dispatch($job->id);

        return response()->json([
            'jobs' => $this->serializeJobs($user),
            'message' => 'Upload ulang dimulai di background.',
        ]);
    }

    public function cancelJob(Request $request, YoutubePublishJob $job): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeOwner($user, $job->user_id);

        if ($job->status === 'queued') {
            $job->forceFill(['status' => 'cancelled'])->save();
        }

        return response()->json([
            'jobs' => $this->serializeJobs($user),
            'ready_sources' => $this->gatherReadySources($user),
            'message' => 'Antrean dibatalkan.',
        ]);
    }

    public function destroyJob(Request $request, YoutubePublishJob $job): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeOwner($user, $job->user_id);
        $job->delete();

        return response()->json([
            'jobs' => $this->serializeJobs($user),
            'ready_sources' => $this->gatherReadySources($user),
            'message' => 'Riwayat upload dihapus.',
        ]);
    }

    private function resolveRedirectUri(Request $request): string
    {
        $configured = trim((string) config('services.google.youtube_redirect', ''));

        return $configured !== '' ? $configured : ($request->getSchemeAndHttpHost().'/auth/youtube/callback');
    }

    private function authorizeOwner(User $user, int $ownerId): void
    {
        if ($user->id !== $ownerId && ! $user->isAdmin()) {
            abort(403, 'Akses ditolak.');
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function serializeChannels(User $user): array
    {
        $channels = YoutubeChannel::query()
            ->where('user_id', $user->id)
            ->orderBy('channel_title')
            ->get();

        return $channels->map(function (YoutubeChannel $ch): array {
            $uploadedToday = YoutubePublishJob::query()
                ->where('youtube_channel_id', $ch->id)
                ->whereIn('status', ['completed', 'uploading'])
                ->where('updated_at', '>=', now()->subDay())
                ->count();

            $queuedCount = YoutubePublishJob::query()
                ->where('youtube_channel_id', $ch->id)
                ->where('status', 'queued')
                ->count();

            return [
                'id' => $ch->id,
                'uuid' => $ch->uuid,
                'channel_id' => $ch->channel_id,
                'channel_title' => $ch->channel_title,
                'channel_handle' => $ch->channel_handle,
                'thumbnail_url' => $ch->thumbnail_url,
                'google_email' => $ch->google_email,
                'category_tag' => $ch->category_tag,
                'oauth_source' => $ch->oauth_source ?: 'platform',
                'default_privacy' => $ch->default_privacy,
                'default_category_id' => $ch->default_category_id,
                'daily_upload_limit' => $ch->daily_upload_limit,
                'min_gap_minutes' => $ch->min_gap_minutes,
                'uploaded_last_24h' => $uploadedToday,
                'queued_count' => $queuedCount,
                'last_uploaded_at' => $ch->last_uploaded_at?->timezone('Asia/Jakarta')->format('d M Y H:i'),
                'last_error' => $ch->last_error,
            ];
        })->values()->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function serializeJobs(User $user): array
    {
        $tz = (string) config('studio.timezone', 'Asia/Jakarta');
        $jobs = YoutubePublishJob::query()
            ->with(['channel:id,uuid,channel_title,channel_handle,category_tag,thumbnail_url'])
            ->where('user_id', $user->id)
            ->latest('id')
            ->limit(60)
            ->get();

        return $jobs->map(fn (YoutubePublishJob $j): array => [
            'uuid' => $j->uuid,
            'source_type' => $j->source_type,
            'title' => $j->title,
            'privacy_status' => $j->privacy_status,
            'effective_privacy' => $j->effective_privacy,
            'playlist_title' => $j->playlist_title,
            'status' => $j->status,
            'progress' => $j->progress,
            'publish_at' => $j->publish_at?->timezone($tz)->format('d M Y H:i').($j->publish_at ? ' WIB' : ''),
            'upload_trigger_at' => $j->upload_trigger_at->timezone($tz)->format('d M Y H:i').' WIB',
            'youtube_video_id' => $j->youtube_video_id,
            'youtube_url' => $j->youtube_url,
            'error_message' => $j->error_message,
            'uploaded_at' => $j->uploaded_at?->timezone($tz)->format('d M Y H:i').($j->uploaded_at ? ' WIB' : ''),
            'channel' => $j->channel ? [
                'uuid' => $j->channel->uuid,
                'title' => $j->channel->channel_title,
                'handle' => $j->channel->channel_handle,
                'category_tag' => $j->channel->category_tag,
                'thumbnail_url' => $j->channel->thumbnail_url,
            ] : null,
        ])->values()->all();
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function gatherReadySources(User $user): array
    {
        $tz = (string) config('studio.timezone', 'Asia/Jakarta');

        /** @var \Illuminate\Support\Collection<int, YoutubePublishJob> $activeJobsByAsset */
        $activeJobsByAsset = YoutubePublishJob::query()
            ->where('user_id', $user->id)
            ->whereIn('status', ['queued', 'uploading', 'completed'])
            ->latest('id')
            ->get()
            ->unique('video_asset_id')
            ->keyBy('video_asset_id');

        $loopByAsset = MusicLoopJob::query()
            ->where('user_id', $user->id)
            ->whereNotNull('output_asset_id')
            ->get(['id', 'title', 'output_asset_id', 'target_duration_minutes'])
            ->keyBy('output_asset_id');

        $albumByAsset = MusicAlbum::query()
            ->where('user_id', $user->id)
            ->whereNotNull('compiled_asset_id')
            ->get(['id', 'title', 'compiled_asset_id'])
            ->keyBy('compiled_asset_id');

        $trackByAsset = MusicAlbumTrack::query()
            ->with('album:id,user_id,title')
            ->whereNotNull('rendered_clip_asset_id')
            ->whereHas('album', fn ($q) => $q->where('user_id', $user->id))
            ->get(['id', 'music_album_id', 'title', 'rendered_clip_asset_id'])
            ->keyBy('rendered_clip_asset_id');

        $autopilotItems = ContentScheduleItem::query()
            ->with(['outputAsset', 'project'])
            ->where('user_id', $user->id)
            ->whereNotNull('output_asset_id')
            ->whereHas('outputAsset', fn ($q) => $q->where('mime', 'like', 'video/%'))
            ->latest('id')
            ->limit(25)
            ->get()
            ->map(function (ContentScheduleItem $it) use ($activeJobsByAsset, $tz, $user): array {
                $existing = $it->output_asset_id !== null ? $activeJobsByAsset->get((int) $it->output_asset_id) : null;
                $bundle = $it->outputAsset !== null
                    ? $this->scheduler->resolveAssetSeoBundle($user, $it->outputAsset, allowAi: false)
                    : null;

                return [
                    'uuid' => $it->uuid,
                    'title' => $it->project?->title ?: $it->topic,
                    'type' => $it->project_type->value,
                    'asset_uuid' => $it->outputAsset?->uuid,
                    'already_uploaded' => $existing !== null,
                    'youtube_status' => $existing?->status,
                    'created_at' => $it->completed_at?->timezone($tz)->format('d M H:i'),
                    'suggested_title' => $bundle['title'] ?? ($it->project?->title ?: $it->topic),
                    'suggested_description' => $bundle['description'] ?? '',
                    'suggested_tags' => $bundle['tags'] ?? [],
                    'suggested_playlist' => $bundle['playlist_title'] ?? null,
                ];
            })->values()->all();

        $albums = MusicAlbum::query()
            ->with(['compiledAsset', 'tracks.renderedClipAsset'])
            ->where('user_id', $user->id)
            ->latest('id')
            ->limit(15)
            ->get()
            ->filter(fn (MusicAlbum $a): bool => $a->compiledAsset !== null || $a->tracks->contains(fn ($t) => $t->renderedClipAsset !== null))
            ->map(function (MusicAlbum $a) use ($activeJobsByAsset): array {
                $readyTracks = $a->tracks->filter(fn ($t) => $t->renderedClipAsset !== null);
                $remainingTracks = $readyTracks->filter(fn ($t) => ! $activeJobsByAsset->has((int) $t->rendered_clip_asset_id))->count();
                $fullRemaining = $a->compiledAsset !== null && ! $activeJobsByAsset->has((int) $a->compiledAsset->id);

                return [
                    'uuid' => $a->uuid,
                    'title' => $a->title,
                    'genre' => $a->genre,
                    'has_full_album' => $a->compiledAsset !== null,
                    'ready_tracks_count' => $readyTracks->count(),
                    'already_uploaded' => ! $fullRemaining && $remainingTracks === 0,
                ];
            })->values()->all();

        $loopJobs = MusicLoopJob::query()
            ->with('outputAsset')
            ->where('user_id', $user->id)
            ->where('status', 'completed')
            ->whereNotNull('output_asset_id')
            ->latest('id')
            ->limit(20)
            ->get()
            ->map(function (MusicLoopJob $l) use ($activeJobsByAsset, $user): array {
                $existing = $l->output_asset_id !== null ? $activeJobsByAsset->get((int) $l->output_asset_id) : null;
                $bundle = $l->outputAsset !== null
                    ? $this->scheduler->resolveAssetSeoBundle($user, $l->outputAsset, allowAi: false)
                    : null;

                return [
                    'uuid' => $l->uuid,
                    'title' => $l->title,
                    'duration_minutes' => $l->target_duration_minutes,
                    'asset_uuid' => $l->outputAsset?->uuid,
                    'already_uploaded' => $existing !== null,
                    'youtube_status' => $existing?->status,
                    'suggested_title' => $bundle['title'] ?? $l->title,
                    'suggested_description' => $bundle['description'] ?? '',
                    'suggested_tags' => $bundle['tags'] ?? [],
                    'suggested_playlist' => $bundle['playlist_title'] ?? null,
                ];
            })->values()->all();

        $videoAssets = Asset::query()
            ->with('project:id,uuid,title,type')
            ->where('user_id', $user->id)
            ->where('mime', 'like', 'video/%')
            ->latest('id')
            ->limit(30)
            ->get()
            ->map(function (Asset $a) use ($activeJobsByAsset, $loopByAsset, $albumByAsset, $trackByAsset, $tz, $user): array {
                $existing = $activeJobsByAsset->get($a->id);
                $title = $this->resolveHumanAssetTitleFromMaps($a, $loopByAsset, $albumByAsset, $trackByAsset);
                $bundle = $this->scheduler->resolveAssetSeoBundle($user, $a, allowAi: false);

                return [
                    'uuid' => $a->uuid,
                    'title' => $title,
                    'project_type' => $a->project?->type?->value ?: ($a->kind->value ?? 'render'),
                    'duration_ms' => $a->duration_ms,
                    'size_mb' => round(((int) $a->size_bytes) / 1048576, 1),
                    'created_at' => $a->created_at?->timezone($tz)->format('d M H:i'),
                    'already_uploaded' => $existing !== null,
                    'youtube_status' => $existing?->status,
                    'url' => $this->assetService->signedUrl($a),
                    'suggested_title' => $bundle['title'] ?: $title,
                    'suggested_description' => $bundle['description'],
                    'suggested_tags' => $bundle['tags'],
                    'suggested_playlist' => $bundle['playlist_title'],
                ];
            })->values()->all();

        return [
            'autopilot_items' => $autopilotItems,
            'albums' => $albums,
            'loop_jobs' => $loopJobs,
            'video_assets' => $videoAssets,
        ];
    }

    private function assetAlreadyActiveInYoutube(User $user, int $videoAssetId): bool
    {
        return YoutubePublishJob::query()
            ->where('user_id', $user->id)
            ->where('video_asset_id', $videoAssetId)
            ->whereIn('status', ['queued', 'uploading', 'completed'])
            ->exists();
    }

    private function resolveHumanAssetTitle(User $user, Asset $asset): string
    {
        $loop = MusicLoopJob::query()->where('user_id', $user->id)->where('output_asset_id', $asset->id)->first();
        if ($loop !== null) {
            return $loop->title;
        }
        $album = MusicAlbum::query()->where('user_id', $user->id)->where('compiled_asset_id', $asset->id)->first();
        if ($album !== null) {
            return "{$album->title} (Full Album)";
        }
        $track = MusicAlbumTrack::query()->with('album:id,title')->where('rendered_clip_asset_id', $asset->id)->first();
        if ($track !== null) {
            return $track->album ? "{$track->title} — {$track->album->title}" : $track->title;
        }

        return $this->resolveHumanAssetTitleFromMaps($asset, collect(), collect(), collect());
    }

    /**
     * @param  \Illuminate\Support\Collection<int|string, MusicLoopJob>  $loopByAsset
     * @param  \Illuminate\Support\Collection<int|string, MusicAlbum>  $albumByAsset
     * @param  \Illuminate\Support\Collection<int|string, MusicAlbumTrack>  $trackByAsset
     */
    private function resolveHumanAssetTitleFromMaps(
        Asset $a,
        \Illuminate\Support\Collection $loopByAsset,
        \Illuminate\Support\Collection $albumByAsset,
        \Illuminate\Support\Collection $trackByAsset,
    ): string {
        if ($a->project !== null && trim((string) $a->project->title) !== '') {
            return trim((string) $a->project->title);
        }

        $loop = $loopByAsset->get($a->id);
        if ($loop !== null && trim((string) $loop->title) !== '') {
            return "{$loop->title} (Loop)";
        }

        $album = $albumByAsset->get($a->id);
        if ($album !== null && trim((string) $album->title) !== '') {
            return "{$album->title} (Full Album)";
        }

        $track = $trackByAsset->get($a->id);
        if ($track !== null && trim((string) $track->title) !== '') {
            $albTitle = $track->album?->title ? " — {$track->album->title}" : '';

            return "{$track->title}{$albTitle} (MV)";
        }

        $meta = is_array($a->meta) ? $a->meta : [];
        foreach (['track_title', 'album_title', 'title', 'original_name'] as $key) {
            if (! empty($meta[$key]) && is_string($meta[$key])) {
                return trim((string) pathinfo($meta[$key], PATHINFO_FILENAME) ?: $meta[$key]);
            }
        }

        $dateLabel = $a->created_at?->timezone((string) config('studio.timezone', 'Asia/Jakarta'))->format('d M H:i');

        return "Video Render #{$a->id}".($dateLabel ? " ({$dateLabel})" : '');
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeCustomOauth(?User $user): array
    {
        $cfg = $user?->youtubeOauthConfig;
        if ($cfg === null) {
            return [
                'configured' => false,
                'client_id' => '',
                'client_secret_hint' => '',
                'label' => '',
            ];
        }

        $plain = $cfg->decryptedClientSecret();
        $len = strlen($plain);
        $hint = $len > 8
            ? substr($plain, 0, 4).str_repeat('•', 8).substr($plain, -4)
            : str_repeat('•', $len);

        return [
            'configured' => true,
            'client_id' => $cfg->client_id,
            'client_secret_hint' => $hint,
            'label' => $cfg->label ?: 'API Pribadi Saya',
        ];
    }
}
