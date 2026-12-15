<?php

declare(strict_types=1);

namespace App\Services\YouTube;

use App\Models\YoutubeChannel;
use App\Models\YoutubePublishJob;
use App\Services\Storage\GoogleOAuthSettingsService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;

final class YouTubeApiService
{
    public const SCOPE_UPLOAD = 'https://www.googleapis.com/auth/youtube.upload';

    public const SCOPE_READONLY = 'https://www.googleapis.com/auth/youtube.readonly';

    public const SCOPE_FULL = 'https://www.googleapis.com/auth/youtube';

    /**
     * Scopes requested when connecting a YouTube channel.
     *
     * @return list<string>
     */
    public static function oauthScopes(): array
    {
        return [
            self::SCOPE_UPLOAD,
            self::SCOPE_READONLY,
            self::SCOPE_FULL,
        ];
    }

    public function ensureAccessToken(YoutubeChannel $channel): string
    {
        $cached = $channel->decryptedAccessToken();
        if ($cached !== null && $cached !== '' && $channel->token_expires_at !== null && $channel->token_expires_at->isAfter(now()->addMinutes(2))) {
            return $cached;
        }

        $refreshToken = $channel->decryptedRefreshToken();
        if ($refreshToken === '') {
            throw new RuntimeException('Refresh token YouTube channel tidak tersedia. Hubungkan ulang channel ini.');
        }

        GoogleOAuthSettingsService::applyConfig();

        $clientId = trim((string) config('services.google.client_id', ''));
        $clientSecret = trim((string) config('services.google.client_secret', ''));

        if ($channel->oauth_source === 'custom' && ! empty($channel->custom_client_id)) {
            $customSecret = $channel->decryptedCustomClientSecret();
            if ($customSecret !== null && $customSecret !== '') {
                $clientId = trim((string) $channel->custom_client_id);
                $clientSecret = $customSecret;
            }
        }

        if ($clientId === '' || $clientSecret === '') {
            throw new RuntimeException('Kredensial Google OAuth untuk channel YouTube ini belum dikonfigurasi.');
        }

        $res = Http::asForm()
            ->timeout(20)
            ->post('https://oauth2.googleapis.com/token', [
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
                'refresh_token' => $refreshToken,
                'grant_type' => 'refresh_token',
            ]);

        if (! $res->successful()) {
            $err = (string) ($res->json('error_description') ?? $res->json('error') ?? 'Gagal memperbarui token akses YouTube.');
            $channel->forceFill(['last_error' => $err])->save();
            throw new RuntimeException($err);
        }

        $token = trim((string) ($res->json('access_token') ?? ''));
        $expiresIn = max(60, (int) ($res->json('expires_in') ?? 3600));
        if ($token === '') {
            throw new RuntimeException('Access token YouTube kosong.');
        }

        $channel->forceFill([
            'access_token_encrypted' => Crypt::encryptString($token),
            'token_expires_at' => now()->addSeconds($expiresIn),
            'last_error' => null,
        ])->save();

        return $token;
    }

    /**
     * Fetch all YouTube channels owned/managed by this OAuth token.
     *
     * @return list<array{channel_id: string, title: string, handle: ?string, thumbnail_url: ?string}>
     */
    public function fetchMyChannels(string $accessToken): array
    {
        $res = Http::withToken($accessToken)
            ->timeout(20)
            ->get('https://www.googleapis.com/youtube/v3/channels', [
                'part' => 'snippet,contentDetails',
                'mine' => 'true',
                'maxResults' => 50,
            ]);

        if (! $res->successful()) {
            $msg = (string) ($res->json('error.message') ?? $res->body());
            if (str_contains(strtolower($msg), 'youtube data api v3 has not been used') || str_contains(strtolower($msg), 'accessnotconfigured')) {
                throw new RuntimeException('YouTube Data API v3 belum diaktifkan di Google Cloud Console project Anda. Aktifkan dulu di API Library Google Cloud.');
            }
            throw new RuntimeException('Gagal membaca channel YouTube: '.$msg);
        }

        $items = $res->json('items');
        if (! is_array($items)) {
            return [];
        }

        $channels = [];
        foreach ($items as $item) {
            if (! is_array($item) || empty($item['id'])) {
                continue;
            }
            $snippet = is_array($item['snippet'] ?? null) ? $item['snippet'] : [];
            $thumbs = is_array($snippet['thumbnails'] ?? null) ? $snippet['thumbnails'] : [];
            $thumbUrl = $thumbs['medium']['url'] ?? $thumbs['default']['url'] ?? $thumbs['high']['url'] ?? null;

            $channels[] = [
                'channel_id' => (string) $item['id'],
                'title' => trim((string) ($snippet['title'] ?? 'YouTube Channel')),
                'handle' => isset($snippet['customUrl']) ? trim((string) $snippet['customUrl']) : null,
                'thumbnail_url' => is_string($thumbUrl) ? $thumbUrl : null,
            ];
        }

        return $channels;
    }

    /**
     * Resumable upload video MP4 to YouTube Data API v3, attach thumbnail & optional playlist.
     *
     * @return array{video_id: string, url: string, effective_privacy: string, note: ?string}
     */
    public function uploadVideo(
        YoutubeChannel $channel,
        YoutubePublishJob $job,
        string $localVideoPath,
        ?string $localThumbnailPath = null,
        ?callable $onProgress = null,
    ): array {
        if (! is_file($localVideoPath)) {
            throw new RuntimeException('Berkas video MP4 tidak ditemukan di server.');
        }

        $accessToken = $this->ensureAccessToken($channel);
        $byteSize = (int) filesize($localVideoPath);
        if ($byteSize <= 0) {
            throw new RuntimeException('Berkas video MP4 berukuran 0 byte.');
        }

        $title = Str::limit(trim((string) $job->title) ?: 'Studio Produksi Video', 100, '');
        $description = Str::limit(trim((string) ($job->description ?? '')), 5000, '');
        $tags = array_values(array_slice(array_filter(array_map(
            fn (mixed $t): string => Str::limit(trim((string) $t), 40, ''),
            is_array($job->tags) ? $job->tags : [],
        )), 0, 25));

        $requestedPrivacy = in_array($job->privacy_status, ['private', 'unlisted', 'public'], true)
            ? $job->privacy_status
            : 'private';

        $hasFuturePublishAt = $job->publish_at !== null && $job->publish_at->isAfter(now()->addMinutes(5));
        $statusPayload = [
            // YouTube API mandates privacyStatus='private' whenever publishAt is specified.
            'privacyStatus' => $hasFuturePublishAt ? 'private' : $requestedPrivacy,
            'selfDeclaredMadeForKids' => false,
        ];
        if ($hasFuturePublishAt) {
            $statusPayload['publishAt'] = $job->publish_at->utc()->format('Y-m-d\TH:i:s\Z');
        }

        $body = [
            'snippet' => [
                'title' => $title,
                'description' => $description,
                'categoryId' => $job->category_id ?: '22',
                'defaultLanguage' => $job->default_language ?: 'id',
            ],
            'status' => $statusPayload,
        ];
        if ($tags !== []) {
            $body['snippet']['tags'] = $tags;
        }

        $init = $this->startResumableSession($accessToken, $byteSize, $body);
        $effectivePrivacy = (string) $statusPayload['privacyStatus'];
        $note = null;

        // If YouTube rejects public/publishAt because OAuth app is still in Testing/Unverified mode, fallback cleanly to Private Draft.
        if (! $init['ok'] && ($hasFuturePublishAt || $requestedPrivacy !== 'private') && $this->isPrivacyOrAuditRejection($init['error'])) {
            $statusPayload = [
                'privacyStatus' => 'private',
                'selfDeclaredMadeForKids' => false,
            ];
            $body['status'] = $statusPayload;
            $init = $this->startResumableSession($accessToken, $byteSize, $body);
            $effectivePrivacy = 'private';
            $note = 'Diunggah sebagai Private Draft (aplikasi Google OAuth belum diaudit YouTube untuk publish Public otomatis).';
        }

        if (! $init['ok']) {
            throw new RuntimeException('Gagal memulai upload YouTube: '.$init['error']);
        }

        $uploadUrl = $init['location'];
        if ($onProgress !== null) {
            $onProgress(12);
        }

        $videoId = $this->streamVideoChunks($uploadUrl, $localVideoPath, $byteSize, $onProgress);
        if ($videoId === '') {
            throw new RuntimeException('Upload selesai tetapi YouTube tidak mengembalikan Video ID.');
        }

        // Attach thumbnail if provided (best-effort)
        if ($localThumbnailPath !== null && is_file($localThumbnailPath)) {
            try {
                $this->uploadThumbnail($channel, $videoId, $localThumbnailPath);
            } catch (\Throwable $e) {
                $note = trim(($note ? $note.' ' : '').'Thumbnail gagal dipasang: '.$e->getMessage());
            }
        }

        // Attach playlist if configured (best-effort)
        $playlistTitle = trim((string) ($job->playlist_title ?? ''));
        if ($playlistTitle !== '') {
            try {
                $this->ensurePlaylistAndAddVideo($channel, $playlistTitle, $videoId);
            } catch (\Throwable $e) {
                $note = trim(($note ? $note.' ' : '').'Playlist dilewati: '.$e->getMessage());
            }
        }

        if ($onProgress !== null) {
            $onProgress(100);
        }

        return [
            'video_id' => $videoId,
            'url' => "https://www.youtube.com/watch?v={$videoId}",
            'effective_privacy' => $effectivePrivacy,
            'note' => $note,
        ];
    }

    public function uploadThumbnail(YoutubeChannel $channel, string $videoId, string $localImagePath): void
    {
        if (! is_file($localImagePath)) {
            return;
        }

        $accessToken = $this->ensureAccessToken($channel);
        $preparedPath = $this->ensureYouTubeSafeThumbnail($localImagePath);
        $cleanupTemp = $preparedPath !== $localImagePath;

        try {
            $bytes = (string) file_get_contents($preparedPath);
            $mime = str_ends_with(strtolower($preparedPath), '.png') ? 'image/png' : 'image/jpeg';

            $res = Http::withToken($accessToken)
                ->withBody($bytes, $mime)
                ->timeout(60)
                ->post("https://www.googleapis.com/upload/youtube/v3/thumbnails/set?videoId=".urlencode($videoId));

            if (! $res->successful()) {
                $err = (string) ($res->json('error.message') ?? $res->body());
                throw new RuntimeException($err);
            }
        } finally {
            if ($cleanupTemp && is_file($preparedPath)) {
                @unlink($preparedPath);
            }
        }
    }

    public function ensurePlaylistAndAddVideo(YoutubeChannel $channel, string $playlistTitle, string $videoId): ?string
    {
        $titleTrim = Str::limit(trim($playlistTitle), 140, '');
        if ($titleTrim === '') {
            return null;
        }

        $accessToken = $this->ensureAccessToken($channel);
        $playlistId = null;

        $list = Http::withToken($accessToken)
            ->timeout(20)
            ->get('https://www.googleapis.com/youtube/v3/playlists', [
                'part' => 'snippet',
                'mine' => 'true',
                'maxResults' => 50,
            ]);

        if ($list->successful()) {
            $items = $list->json('items');
            if (is_array($items)) {
                foreach ($items as $pl) {
                    $existingTitle = trim((string) ($pl['snippet']['title'] ?? ''));
                    if (strcasecmp($existingTitle, $titleTrim) === 0 && ! empty($pl['id'])) {
                        $playlistId = (string) $pl['id'];
                        break;
                    }
                }
            }
        }

        if ($playlistId === null) {
            $created = Http::withToken($accessToken)
                ->timeout(20)
                ->post('https://www.googleapis.com/youtube/v3/playlists?part=snippet,status', [
                    'snippet' => [
                        'title' => $titleTrim,
                        'description' => "Playlist resmi: {$titleTrim}",
                    ],
                    'status' => [
                        'privacyStatus' => in_array($channel->default_privacy, ['private', 'unlisted', 'public'], true)
                            ? $channel->default_privacy
                            : 'private',
                    ],
                ]);

            if ($created->successful() && ! empty($created->json('id'))) {
                $playlistId = (string) $created->json('id');
            }
        }

        if ($playlistId === null) {
            return null;
        }

        Http::withToken($accessToken)
            ->timeout(20)
            ->post('https://www.googleapis.com/youtube/v3/playlistItems?part=snippet', [
                'snippet' => [
                    'playlistId' => $playlistId,
                    'resourceId' => [
                        'kind' => 'youtube#video',
                        'videoId' => $videoId,
                    ],
                ],
            ]);

        return $playlistId;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{ok: bool, location: string, error: string}
     */
    private function startResumableSession(string $accessToken, int $byteSize, array $body): array
    {
        $res = Http::withToken($accessToken)
            ->withHeaders([
                'X-Upload-Content-Length' => (string) $byteSize,
                'X-Upload-Content-Type' => 'video/mp4',
                'Content-Type' => 'application/json; charset=UTF-8',
            ])
            ->timeout(30)
            ->post('https://www.googleapis.com/upload/youtube/v3/videos?uploadType=resumable&part=snippet,status', $body);

        if (! $res->successful()) {
            $msg = (string) ($res->json('error.message') ?? $res->body());

            return ['ok' => false, 'location' => '', 'error' => $msg];
        }

        $location = trim($res->header('Location'));
        if ($location === '') {
            return ['ok' => false, 'location' => '', 'error' => 'Header Location upload YouTube kosong.'];
        }

        return ['ok' => true, 'location' => $location, 'error' => ''];
    }

    private function streamVideoChunks(
        string $uploadUrl,
        string $localVideoPath,
        int $byteSize,
        ?callable $onProgress = null,
    ): string {
        $handle = fopen($localVideoPath, 'rb');
        if (! is_resource($handle)) {
            throw new RuntimeException('Gagal membuka file MP4 lokal untuk streaming upload ke YouTube.');
        }

        $chunkSize = 8 * 1024 * 1024; // 8MB multiple of 256KB required by YouTube Resumable API
        $offset = 0;
        $videoId = '';

        try {
            while (! feof($handle) && $offset < $byteSize) {
                $chunk = '';
                while (strlen($chunk) < $chunkSize && ! feof($handle)) {
                    $piece = fread($handle, $chunkSize - strlen($chunk));
                    if ($piece === false || $piece === '') {
                        break;
                    }
                    $chunk .= $piece;
                }

                $len = strlen($chunk);
                if ($len === 0) {
                    break;
                }

                $end = $offset + $len - 1;
                $res = Http::withHeaders([
                    'Content-Type' => 'video/mp4',
                    'Content-Length' => (string) $len,
                    'Content-Range' => "bytes {$offset}-{$end}/{$byteSize}",
                ])
                    ->withBody($chunk, 'video/mp4')
                    ->timeout(240)
                    ->put($uploadUrl);

                $status = $res->status();
                if ($status === 308) {
                    $offset += $len;
                    if ($onProgress !== null) {
                        $pct = (int) min(92, max(15, 15 + round(($offset / $byteSize) * 77)));
                        $onProgress($pct);
                    }

                    continue;
                }

                if ($status >= 200 && $status < 300) {
                    $videoId = (string) ($res->json('id') ?? '');
                    if ($onProgress !== null) {
                        $onProgress(95);
                    }
                    break;
                }

                $err = (string) ($res->json('error.message') ?? $res->body());
                throw new RuntimeException("Chunk upload gagal (HTTP {$status}): {$err}");
            }
        } finally {
            fclose($handle);
        }

        return $videoId;
    }

    private function isPrivacyOrAuditRejection(string $errorMsg): bool
    {
        $low = strtolower($errorMsg);

        return str_contains($low, 'privacy')
            || str_contains($low, 'publishat')
            || str_contains($low, 'unverified')
            || str_contains($low, 'audit')
            || str_contains($low, 'terms');
    }

    private function ensureYouTubeSafeThumbnail(string $sourcePath): string
    {
        $size = @filesize($sourcePath) ?: 0;
        $ext = strtolower(pathinfo($sourcePath, PATHINFO_EXTENSION));
        if ($size > 0 && $size <= 1_900_000 && in_array($ext, ['jpg', 'jpeg', 'png'], true)) {
            return $sourcePath;
        }

        $tmpJpg = sys_get_temp_dir().'/yt_thumb_'.Str::uuid().'.jpg';
        $ffmpeg = (string) config('studio.render.ffmpeg_bin', 'ffmpeg');
        $proc = Process::timeout(20)->run([
            $ffmpeg, '-y', '-i', $sourcePath,
            '-vf', 'scale=1280:720:force_original_aspect_ratio=decrease,pad=1280:720:(ow-iw)/2:(oh-ih)/2',
            '-q:v', '3',
            $tmpJpg,
        ]);

        if ($proc->successful() && is_file($tmpJpg) && filesize($tmpJpg) > 0) {
            return $tmpJpg;
        }

        return $sourcePath;
    }
}
