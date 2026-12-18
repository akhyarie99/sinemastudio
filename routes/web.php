<?php

declare(strict_types=1);

use App\Http\Controllers\Ad\AdController;
use App\Http\Controllers\Admin\AdminController;
use App\Http\Controllers\Admin\AdminMusicController;
use App\Http\Controllers\AssetController;
use App\Http\Controllers\Auth\GoogleAuthController;
use App\Http\Controllers\Autopilot\AutopilotController;
use App\Http\Controllers\Batch\BatchController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\Credit\CreditController;
use App\Http\Controllers\ExtensionController;
use App\Http\Controllers\JobStatusController;
use App\Http\Controllers\Key\ApiKeyController;
use App\Http\Controllers\Motion\MotionController;
use App\Http\Controllers\Music\MusicAlbumController;
use App\Http\Controllers\Music\MusicController;
use App\Http\Controllers\Music\MusicLoopController;
use App\Http\Controllers\Podcast\PodcastController;
use App\Http\Controllers\PreferenceController;
use App\Http\Controllers\PrivacyController;
use App\Http\Controllers\Project\MergerController;
use App\Http\Controllers\Project\ProjectController;
use App\Http\Controllers\Project\SeriesController;
use App\Http\Controllers\Project\VideoAiController;
use App\Http\Controllers\Render\RenderController;
use App\Http\Controllers\Scene\SceneController;
use App\Http\Controllers\Shot\ShotController;
use App\Http\Controllers\Storage\GoogleDriveController;
use App\Http\Controllers\Topup\MidtransWebhookController;
use App\Http\Controllers\Topup\TopupController;
use App\Http\Controllers\Visualizer\VisualizerController;
use App\Http\Controllers\Voice\VoiceStudioController;
use App\Http\Controllers\YouTube\YouTubeController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function (Request $request) {
    if ($request->user() !== null) {
        return redirect()->route('dashboard');
    }

    $demoAccounts = [];
    if (app()->environment('local') && config('app.debug')) {
        $demoAccounts = \App\Models\User::query()
            ->whereIn('email', [
                'budi.santoso@contoh.test',
                'rina.wulandari@contoh.test',
                'admin@sinemastudio.test',
            ])
            ->orderByDesc('credit_balance')
            ->get(['name', 'email', 'role', 'credit_balance'])
            ->map(fn (\App\Models\User $u): array => [
                'name' => $u->name,
                'email' => $u->email,
                'role' => $u->role->value,
                'credits' => $u->credit_balance,
            ])
            ->values()
            ->all();
    }

    $visualStyles = \App\Models\VisualStyle::query()
        ->where('is_active', true)
        ->orderBy('sort')
        ->get(['slug', 'name', 'icon', 'description'])
        ->toArray();

    $motionStyles = \App\Models\MotionStyle::query()
        ->where('is_active', true)
        ->orderBy('sort')
        ->get(['slug', 'name', 'tagline', 'description', 'renderer'])
        ->toArray();

    $creditPackages = \App\Models\CreditPackage::query()
        ->where('is_active', true)
        ->orderBy('sort')
        ->get(['slug', 'name', 'credits', 'price_idr', 'badge', 'perks'])
        ->toArray();

    $faqs = \App\Models\Faq::query()
        ->where('is_active', true)
        ->orderBy('sort')
        ->get(['id', 'topic', 'question', 'answer_md'])
        ->toArray();

    return Inertia::render('Home', [
        'demoAccounts' => $demoAccounts,
        'visualStyles' => $visualStyles,
        'motionStyles' => $motionStyles,
        'creditPackages' => $creditPackages,
        'faqs' => $faqs,
        'languagesCount' => \App\Models\Language::query()->where('is_active', true)->count(),
        'nichesCount' => \App\Models\Niche::query()->where('is_active', true)->count(),
    ]);
})->name('home');

Route::middleware('throttle:login')->group(function (): void {
    Route::get('/auth/google/redirect', [GoogleAuthController::class, 'redirect'])->name('auth.google.redirect');
    Route::get('/auth/google/callback', [GoogleAuthController::class, 'callback'])->name('auth.google.callback');

    if (app()->environment('local') && config('app.debug')) {
        Route::post('/auth/demo-login', [GoogleAuthController::class, 'demoLogin'])->name('auth.demo.login');
    }
});

Route::post('/logout', [GoogleAuthController::class, 'logout'])
    ->middleware('auth')
    ->name('logout');

Route::post('/webhooks/midtrans', [MidtransWebhookController::class, 'handle'])
    ->name('webhooks.midtrans');

Route::get('/legal/terms', [PrivacyController::class, 'terms'])->name('legal.terms');
Route::get('/legal/privacy', [PrivacyController::class, 'privacy'])->name('legal.privacy');

// Cross-browser / cross-profile YouTube OAuth connect (uses single-use cache state instead of session cookie)
Route::get('/youtube/link-connect/{token}', [YouTubeController::class, 'linkConnect'])->name('youtube.link_connect');
Route::get('/auth/youtube/callback', [YouTubeController::class, 'callback'])->name('auth.youtube.callback');

Route::middleware(['auth', 'banned', 'device.session'])->group(function (): void {
    Route::get('/dashboard', function () {
        return Inertia::render('Dashboard');
    })->name('dashboard');

    Route::get('/motion/{project}', [MotionController::class, 'show'])->name('motion.show');
    Route::get('/voice/{project}', [VoiceStudioController::class, 'show'])->name('voice.show');
    Route::get('/visualizer/{project}', [VisualizerController::class, 'show'])->name('visualizer.show');
    Route::get('/podcast/{project}', [PodcastController::class, 'show'])->name('podcast.show');
    Route::get('/ad/{project}', [AdController::class, 'show'])->name('ad.show');
    Route::get('/extensions/sinema-flow-companion.zip', [ExtensionController::class, 'downloadFlowCompanion'])
        ->name('extensions.flow_companion');
    Route::get('/autopilot', [AutopilotController::class, 'index'])->name('autopilot.index');
    Route::get('/auth/google-drive/redirect', [GoogleDriveController::class, 'redirect'])->name('auth.google_drive.redirect');
    Route::get('/auth/google-drive/callback', [GoogleDriveController::class, 'callback'])->name('auth.google_drive.callback');
    Route::get('/youtube', [YouTubeController::class, 'index'])->name('youtube.index');
    Route::get('/auth/youtube/redirect', [YouTubeController::class, 'redirect'])->name('auth.youtube.redirect');
    Route::get('/projects', [ProjectController::class, 'page'])->name('projects.page');
    Route::get('/series', [SeriesController::class, 'index'])->name('series.index');
    Route::get('/series/{series}', [SeriesController::class, 'show'])->name('series.show');
    Route::get('/music', [MusicController::class, 'index'])->name('music.index');
    Route::get('/albums/{album}', [MusicAlbumController::class, 'show'])->name('albums.show');
    Route::get('/projects/{project}/storyboard', [VideoAiController::class, 'storyboard'])->name('projects.storyboard');
    Route::get('/projects/{project}/merger', [MergerController::class, 'show'])->name('projects.merger');

    Route::middleware('admin')->prefix('admin')->group(function (): void {
        Route::get('/', [AdminController::class, 'index'])->name('admin.index');
        Route::put('/users/{user}', [AdminController::class, 'updateUser'])->name('admin.users.update');
        Route::delete('/users/{user}', [AdminController::class, 'destroyUser'])->name('admin.users.destroy');
        Route::post('/users/{user}/ban', [AdminController::class, 'toggleBan'])->name('admin.users.ban');
        Route::post('/users/{user}/credits', [AdminController::class, 'adjustCredits'])->name('admin.users.credits');
        Route::post('/orders/manual', [AdminController::class, 'createManualOrder'])->name('admin.orders.manual');
        Route::post('/orders/{order:uuid}/approve', [AdminController::class, 'approveManualOrder'])->name('admin.orders.approve');
        Route::post('/models/{aiModel}/toggle', [AdminController::class, 'toggleModel'])->name('admin.models.toggle');
        Route::post('/announcements', [AdminController::class, 'createAnnouncement'])->name('admin.announcements.store');
        Route::post('/settings', [AdminController::class, 'updateSetting'])->name('admin.settings.update');
        Route::post('/feature-flag', [AdminController::class, 'toggleFeatureFlag'])->name('admin.feature_flag');
        Route::get('/gateway/wa-status', [AdminController::class, 'waDeviceStatus'])->name('admin.gateway.wa_status');
        Route::post('/gateway/test-email', [AdminController::class, 'testEmail'])->name('admin.gateway.test_email');
        Route::post('/gateway/test-wa', [AdminController::class, 'testWa'])->name('admin.gateway.test_wa');
        Route::post('/gateway/google-oauth', [AdminController::class, 'saveGoogleOAuth'])->name('admin.gateway.google_oauth');
        Route::delete('/gateway/google-oauth', [AdminController::class, 'clearGoogleOAuth'])->name('admin.gateway.google_oauth.clear');

        Route::post('/music/settings', [AdminMusicController::class, 'saveSettings'])->name('admin.music.settings');
        Route::post('/music/check-quota', [AdminMusicController::class, 'checkQuota'])->name('admin.music.check_quota');
        Route::post('/music/toggle-pause', [AdminMusicController::class, 'togglePause'])->name('admin.music.toggle_pause');
        Route::post('/music/dispatch-tick', [AdminMusicController::class, 'dispatchTick'])->name('admin.music.dispatch_tick');
        Route::post('/music/presets', [AdminMusicController::class, 'storePreset'])->name('admin.music.presets.store');
        Route::delete('/music/presets/{preset}', [AdminMusicController::class, 'destroyPreset'])->name('admin.music.presets.destroy');
        Route::post('/music/blocklist', [AdminMusicController::class, 'storeBlocklist'])->name('admin.music.blocklist.store');
        Route::delete('/music/blocklist/{term}', [AdminMusicController::class, 'destroyBlocklist'])->name('admin.music.blocklist.destroy');
        Route::post('/music/generations/{generation}/refund', [AdminMusicController::class, 'refundGeneration'])->name('admin.music.generations.refund');
        Route::post('/music/generations/{generation}/retry-download', [AdminMusicController::class, 'retryDownload'])->name('admin.music.generations.retry_download');
    });

    Route::middleware('throttle:api')->prefix('api')->group(function (): void {
        Route::get('/catalog', [CatalogController::class, 'index'])->name('api.catalog');
        Route::get('/credits', [CreditController::class, 'index'])->name('api.credits.index');

        Route::post('/preferences/dismiss-announcement', [PreferenceController::class, 'dismissAnnouncement'])
            ->name('api.preferences.dismiss_announcement');
        Route::patch('/preferences/locale', [PreferenceController::class, 'updateLocale'])
            ->name('api.preferences.locale');

        Route::get('/keys/{provider}', [ApiKeyController::class, 'index'])->name('api.keys.index');
        Route::post('/keys/{provider}', [ApiKeyController::class, 'store'])->name('api.keys.store');
        Route::post('/keys/{provider}/test', [ApiKeyController::class, 'test'])->name('api.keys.test');
        Route::delete('/keys/{provider}/{apiKey}', [ApiKeyController::class, 'destroy'])->name('api.keys.destroy');

        Route::get('/projects', [ProjectController::class, 'index'])->name('api.projects.index');
        Route::post('/projects', [ProjectController::class, 'store'])->name('api.projects.store');
        Route::post('/projects/import', [ProjectController::class, 'import'])->name('api.projects.import');
        Route::get('/projects/{project}', [ProjectController::class, 'show'])->name('api.projects.show');
        Route::patch('/projects/{project}', [ProjectController::class, 'update'])->name('api.projects.update');
        Route::delete('/projects/{project}', [ProjectController::class, 'destroy'])->name('api.projects.destroy');
        Route::post('/projects/{project}/duplicate', [ProjectController::class, 'duplicate'])->name('api.projects.duplicate');
        Route::get('/projects/{project}/export', [ProjectController::class, 'export'])->name('api.projects.export');

        Route::middleware('throttle:generate')->group(function (): void {
            Route::post('/projects/{project}/angles', [VideoAiController::class, 'generateAngles'])
                ->name('api.projects.angles');
            Route::post('/projects/{project}/script', [VideoAiController::class, 'generateScript'])
                ->name('api.projects.script');
            Route::post('/series', [SeriesController::class, 'store'])
                ->name('api.series.store');
            Route::post('/series/{series}/outline', [SeriesController::class, 'generateOutline'])
                ->name('api.series.outline');
            Route::post('/series/{series}/append', [SeriesController::class, 'appendParts'])
                ->name('api.series.append');
            Route::post('/series/{series}/episodes', [SeriesController::class, 'buildEpisodes'])
                ->name('api.series.episodes');
            Route::post('/scenes/{scene}/voice', [SceneController::class, 'generateVoice'])
                ->name('api.scenes.voice');
            Route::post('/shots/{shot}/image', [ShotController::class, 'generateImage'])
                ->name('api.shots.image');
            Route::post('/shots/{shot}/video', [ShotController::class, 'generateVideo'])
                ->name('api.shots.video');
            Route::post('/projects/{project}/batches', [BatchController::class, 'store'])
                ->name('api.batches.store');

            Route::post('/projects/{project}/motion/script', [MotionController::class, 'generateScript'])
                ->name('api.motion.script');
            Route::post('/projects/{project}/motion/voice', [MotionController::class, 'generateVoice'])
                ->name('api.motion.voice');
            Route::post('/projects/{project}/motion/plan', [MotionController::class, 'generatePlan'])
                ->name('api.motion.plan.generate');

            Route::post('/projects/{project}/voice/script', [VoiceStudioController::class, 'generateScript'])
                ->name('api.voice.script');
            Route::post('/projects/{project}/voice/audio', [VoiceStudioController::class, 'generateAudio'])
                ->name('api.voice.audio');
            Route::post('/tools/arabic-harakat', [VoiceStudioController::class, 'vocalizeArabic'])
                ->name('api.tools.arabic_harakat');

            Route::post('/projects/{project}/visualizer/sync', [VisualizerController::class, 'syncLyrics'])
                ->name('api.visualizer.sync');

            Route::post('/projects/{project}/podcast/script', [PodcastController::class, 'generateScript'])
                ->name('api.podcast.script');
            Route::post('/projects/{project}/podcast/audio', [PodcastController::class, 'generateAudio'])
                ->name('api.podcast.audio');
            Route::post('/projects/{project}/podcast/turns/{index}/image', [PodcastController::class, 'generateTurnImage'])
                ->name('api.podcast.turn_image');
            Route::post('/projects/{project}/podcast/master-ref', [PodcastController::class, 'handleMasterRef'])
                ->name('api.podcast.master_ref');
        });

        Route::put('/projects/{project}/podcast/state', [PodcastController::class, 'saveState'])
            ->name('api.podcast.state');
        Route::post('/projects/{project}/podcast/turns/{index}/media', [PodcastController::class, 'uploadTurnMedia'])
            ->name('api.podcast.turn_media');
        Route::get('/projects/{project}/podcast/flow-packet', [PodcastController::class, 'flowPacket'])
            ->name('api.podcast.flow_packet');

        // Studio Iklan Produk Per-Detik (Multi-Produk Spec Ad)
        Route::put('/projects/{project}/ad/state', [AdController::class, 'saveState'])
            ->name('api.ad.state');
        Route::post('/projects/{project}/ad/preset', [AdController::class, 'applyPreset'])
            ->name('api.ad.preset');
        Route::post('/projects/{project}/ad/upload', [AdController::class, 'uploadMedia'])
            ->name('api.ad.upload');
        Route::post('/projects/{project}/ad/beat-sheet', [AdController::class, 'generateBeatSheet'])
            ->middleware('throttle:generate')
            ->name('api.ad.beat_sheet');
        Route::post('/projects/{project}/ad/beats/{index}/image', [AdController::class, 'generateBeatImage'])
            ->middleware('throttle:generate')
            ->name('api.ad.beat_image');

        Route::put('/projects/{project}/visualizer/state', [VisualizerController::class, 'saveState'])
            ->name('api.visualizer.state');
        Route::post('/projects/{project}/visualizer/audio', [VisualizerController::class, 'uploadAudio'])
            ->name('api.visualizer.audio');
        Route::post('/projects/{project}/visualizer/select-audio', [VisualizerController::class, 'selectAudio'])
            ->name('api.visualizer.select_audio');
        Route::post('/projects/{project}/visualizer/media', [VisualizerController::class, 'uploadMedia'])
            ->name('api.visualizer.media');
        Route::post('/projects/{project}/visualizer/logo', [VisualizerController::class, 'uploadLogo'])
            ->name('api.visualizer.logo');
        Route::get('/visualizer/quran/surahs', [VisualizerController::class, 'quranSurahs'])
            ->name('api.visualizer.quran.surahs');
        Route::post('/visualizer/quran/ayahs', [VisualizerController::class, 'quranAyahs'])
            ->name('api.visualizer.quran.ayahs');

        Route::get('/series/{series}/status', [SeriesController::class, 'status'])
            ->name('api.series.status');
        Route::put('/series/{series}', [SeriesController::class, 'update'])
            ->name('api.series.update');
        Route::delete('/series/{series}', [SeriesController::class, 'destroy'])
            ->name('api.series.destroy');
        Route::post('/series/{series}/character-dna', [SeriesController::class, 'saveCharacterDna'])
            ->name('api.series.character_dna');

        Route::post('/projects/{project}/character-dna', [VideoAiController::class, 'saveCharacterDna'])
            ->name('api.projects.character_dna');
        Route::get('/projects/{project}/flow-packet', [VideoAiController::class, 'flowPacket'])
            ->name('api.projects.flow_packet');
        Route::patch('/scenes/{scene}', [SceneController::class, 'update'])->name('api.scenes.update');
        Route::patch('/shots/{shot}', [ShotController::class, 'update'])->name('api.shots.update');
        Route::post('/shots/{shot}/upload', [ShotController::class, 'upload'])->name('api.shots.upload');

        Route::post('/batches/{batch}/cancel', [BatchController::class, 'cancel'])->name('api.batches.cancel');
        Route::post('/batches/{batch}/retry-failed', [BatchController::class, 'retryFailed'])->name('api.batches.retry_failed');
        Route::get('/batches/{batch}/stream', [BatchController::class, 'stream'])->name('api.batches.stream');

        Route::post('/projects/{project}/motion/upload-audio', [MotionController::class, 'uploadAudio'])
            ->name('api.motion.upload_audio');
        Route::put('/projects/{project}/motion/plan', [MotionController::class, 'updatePlan'])
            ->name('api.motion.plan.update');
        Route::get('/projects/{project}/motion/flow-packet', [MotionController::class, 'flowPacket'])
            ->name('api.motion.flow_packet');
        Route::post('/projects/{project}/motion/scenes/{index}/video', [MotionController::class, 'uploadSceneVideo'])
            ->name('api.motion.scene_video');

        Route::get('/jobs/{job}', [JobStatusController::class, 'show'])->name('api.jobs.show');

        Route::post('/render/authorize', [RenderController::class, 'authorizeRender'])->name('api.render.authorize');
        Route::post('/render/complete', [RenderController::class, 'completeRender'])->name('api.render.complete');
        Route::post('/projects/{project}/render-guarantee', [RenderController::class, 'purchaseGuarantee'])
            ->name('api.render.guarantee');

        Route::post('/projects/{project}/bgm', [MergerController::class, 'uploadBgm'])->name('api.projects.bgm');
        Route::post('/projects/{project}/watermark-logo', [MergerController::class, 'uploadWatermarkLogo'])
            ->name('api.projects.watermark_logo');
        Route::post('/scenes/{scene}/upload-voice', [MergerController::class, 'uploadSceneVoice'])
            ->name('api.scenes.upload_voice');
        Route::post('/projects/{project}/apply-camera-all', [MergerController::class, 'applyCameraAll'])
            ->name('api.projects.apply_camera_all');

        Route::get('/topups', [TopupController::class, 'index'])->name('api.topups.index');
        Route::post('/topups', [TopupController::class, 'store'])
            ->middleware('throttle:topup')
            ->name('api.topups.store');

        Route::get('/assets/{asset}/url', [AssetController::class, 'url'])->name('api.assets.url');

        Route::get('/account/export', [PrivacyController::class, 'exportData'])->name('api.account.export');
        Route::post('/account/phone-wa', [PreferenceController::class, 'updatePhoneWa'])->name('api.account.phone_wa');
        Route::delete('/account', [PrivacyController::class, 'deleteAccount'])->name('api.account.delete');

        Route::get('/autopilot/schedules', [AutopilotController::class, 'list'])->name('api.autopilot.list');
        Route::post('/autopilot/topics', [AutopilotController::class, 'generateTopics'])
            ->middleware('throttle:generate')
            ->name('api.autopilot.topics');
        Route::post('/autopilot/schedules', [AutopilotController::class, 'store'])->name('api.autopilot.store');
        Route::post('/autopilot/schedules/{schedule}/run-now', [AutopilotController::class, 'runNow'])->name('api.autopilot.run_now');
        Route::post('/autopilot/schedules/{schedule}/retry-failed', [AutopilotController::class, 'retryAllFailed'])->name('api.autopilot.retry_failed');
        Route::post('/autopilot/schedules/{schedule}/toggle', [AutopilotController::class, 'toggle'])->name('api.autopilot.toggle');
        Route::delete('/autopilot/schedules/{schedule}', [AutopilotController::class, 'destroy'])->name('api.autopilot.destroy');
        Route::post('/autopilot/items/{item}/approve-render', [AutopilotController::class, 'approveRender'])->name('api.autopilot.items.approve');
        Route::post('/autopilot/items/{item}/retry', [AutopilotController::class, 'retryItem'])->name('api.autopilot.items.retry');
        Route::post('/autopilot/items/{item}/cancel', [AutopilotController::class, 'cancelItem'])->name('api.autopilot.items.cancel');

        Route::patch('/drive/settings', [GoogleDriveController::class, 'updateSettings'])->name('api.drive.settings');
        Route::get('/drive/upload-session', [GoogleDriveController::class, 'uploadSession'])->name('api.drive.upload_session');
        Route::post('/drive/backup-now', [GoogleDriveController::class, 'backupNow'])->name('api.drive.backup_now');
        Route::post('/drive/purge-now', [GoogleDriveController::class, 'purgeNow'])->name('api.drive.purge_now');
        Route::delete('/drive/disconnect', [GoogleDriveController::class, 'disconnect'])->name('api.drive.disconnect');
        Route::post('/assets/{asset}/restore-drive', [GoogleDriveController::class, 'restoreAsset'])->name('api.assets.restore_drive');

        // Musik AI (MuGen) & Studio Album + Video Clip
        Route::get('/music/generations', [MusicController::class, 'listGenerations'])->name('api.music.index');
        Route::get('/music/download-all-zip', [MusicController::class, 'downloadAllZip'])->name('api.music.download_all_zip');
        Route::post('/music/lyrics', [MusicController::class, 'generateLyrics'])
            ->middleware('throttle:generate')
            ->name('api.music.lyrics');
        Route::post('/music/generate', [MusicController::class, 'store'])
            ->middleware('throttle:generate')
            ->name('api.music.store');
        Route::get('/music/generations/{generation}', [MusicController::class, 'show'])->name('api.music.show');
        Route::post('/music/generations/{generation}/retry-download', [MusicController::class, 'retryDownload'])->name('api.music.retry_download');
        Route::delete('/music/generations/{generation}', [MusicController::class, 'destroy'])->name('api.music.destroy');
        Route::post('/projects/{project}/music/suggest', [MusicController::class, 'suggestFromProject'])
            ->middleware('throttle:generate')
            ->name('api.projects.music.suggest');
        Route::post('/projects/{project}/music/attach/{musicFile}', [MusicController::class, 'attachToProjectBgm'])
            ->name('api.projects.music.attach_bgm');

        Route::post('/albums', [MusicAlbumController::class, 'store'])
            ->middleware('throttle:generate')
            ->name('api.albums.store');
        Route::get('/albums/{album}/status', [MusicAlbumController::class, 'status'])->name('api.albums.status');
        Route::post('/albums/{album}/plan', [MusicAlbumController::class, 'generatePlan'])
            ->middleware('throttle:generate')
            ->name('api.albums.plan');
        Route::post('/albums/{album}/seo', [MusicAlbumController::class, 'generateAlbumSeo'])
            ->middleware('throttle:generate')
            ->name('api.albums.seo');
        Route::post('/albums/{album}/thumbnail', [MusicAlbumController::class, 'generateAlbumThumbnail'])
            ->middleware('throttle:generate')
            ->name('api.albums.thumbnail');
        Route::post('/albums/{album}/generate-all-music', [MusicAlbumController::class, 'generateAllTracksMusic'])
            ->middleware('throttle:generate')
            ->name('api.albums.generate_all_music');
        Route::get('/albums/{album}/flow-packet', [MusicAlbumController::class, 'flowPacket'])->name('api.albums.flow_packet');
        Route::post('/albums/{album}/compile', [MusicAlbumController::class, 'compileAlbum'])->name('api.albums.compile');
        Route::delete('/albums/{album}', [MusicAlbumController::class, 'destroy'])->name('api.albums.destroy');

        Route::patch('/album-tracks/{track}', [MusicAlbumController::class, 'updateTrack'])->name('api.album_tracks.update');
        Route::post('/album-tracks/{track}/seo', [MusicAlbumController::class, 'generateTrackSeo'])
            ->middleware('throttle:generate')
            ->name('api.album_tracks.seo');
        Route::post('/album-tracks/{track}/thumbnail', [MusicAlbumController::class, 'generateTrackThumbnail'])
            ->middleware('throttle:generate')
            ->name('api.album_tracks.thumbnail');
        Route::post('/album-tracks/{track}/generate-music', [MusicAlbumController::class, 'generateTrackMusic'])
            ->middleware('throttle:generate')
            ->name('api.album_tracks.generate_music');
        Route::post('/album-tracks/{track}/generate-images', [MusicAlbumController::class, 'generateTrackClipImages'])
            ->middleware('throttle:generate')
            ->name('api.album_tracks.generate_images');
        Route::post('/album-tracks/{track}/upload-audio', [MusicAlbumController::class, 'uploadTrackAudio'])
            ->name('api.album_tracks.upload_audio');
        Route::post('/album-tracks/{track}/upload-shot-media', [MusicAlbumController::class, 'uploadTrackShotMedia'])
            ->name('api.album_tracks.upload_shot_media');
        Route::post('/album-tracks/{track}/render-mv', [MusicAlbumController::class, 'renderSingleTrack'])
            ->name('api.album_tracks.render_mv');

        // Looping Relaksasi 1–10 Jam (Stream-Copy + Overlay + Visualizer + Drive Offload)
        Route::get('/music/loop', [MusicLoopController::class, 'index'])->name('api.music.loop.index');
        Route::post('/music/loop/upload', [MusicLoopController::class, 'uploadAsset'])->name('api.music.loop.upload');
        Route::post('/music/loop/preset-visual', [MusicLoopController::class, 'createPresetVisual'])->name('api.music.loop.preset_visual');
        Route::post('/music/loop/generate-visual', [MusicLoopController::class, 'generateAiVisual'])
            ->middleware('throttle:generate')
            ->name('api.music.loop.generate_visual');
        Route::post('/music/loop', [MusicLoopController::class, 'store'])->name('api.music.loop.store');
        Route::post('/music/loop/from-video', [MusicLoopController::class, 'storeFromVideo'])->name('api.music.loop.from_video');
        Route::get('/music/loop/{loopJob}', [MusicLoopController::class, 'show'])->name('api.music.loop.show');
        Route::delete('/music/loop/{loopJob}', [MusicLoopController::class, 'destroy'])->name('api.music.loop.destroy');

        // YouTube Multi-Channel Auto-Publisher
        Route::post('/youtube/connect-link', [YouTubeController::class, 'createConnectLink'])->name('api.youtube.connect_link');
        Route::post('/youtube/custom-oauth', [YouTubeController::class, 'saveCustomOauth'])->name('api.youtube.custom_oauth.save');
        Route::delete('/youtube/custom-oauth', [YouTubeController::class, 'clearCustomOauth'])->name('api.youtube.custom_oauth.clear');
        Route::get('/youtube/channels', [YouTubeController::class, 'listChannels'])->name('api.youtube.channels');
        Route::patch('/youtube/channels/{channel}', [YouTubeController::class, 'updateChannel'])->name('api.youtube.channels.update');
        Route::delete('/youtube/channels/{channel}', [YouTubeController::class, 'disconnectChannel'])->name('api.youtube.channels.destroy');
        Route::get('/youtube/jobs', [YouTubeController::class, 'listJobs'])->name('api.youtube.jobs');
        Route::post('/youtube/dispatch-now', [YouTubeController::class, 'dispatchNow'])->name('api.youtube.dispatch_now');
        Route::post('/youtube/suggest-seo', [YouTubeController::class, 'suggestSeo'])->name('api.youtube.suggest_seo');
        Route::post('/youtube/queue/album/{album}', [YouTubeController::class, 'queueAlbum'])->name('api.youtube.queue_album');
        Route::post('/youtube/queue/track/{track}', [YouTubeController::class, 'queueTrack'])->name('api.youtube.queue_track');
        Route::post('/youtube/queue/autopilot-item/{item}', [YouTubeController::class, 'queueAutopilotItem'])->name('api.youtube.queue_autopilot');
        Route::post('/youtube/queue/loop/{loopJob}', [YouTubeController::class, 'queueLoopJob'])->name('api.youtube.queue_loop');
        Route::post('/youtube/queue/asset', [YouTubeController::class, 'queueAsset'])->name('api.youtube.queue_asset');
        Route::post('/youtube/jobs/{job}/retry', [YouTubeController::class, 'retryJob'])->name('api.youtube.jobs.retry');
        Route::post('/youtube/jobs/{job}/cancel', [YouTubeController::class, 'cancelJob'])->name('api.youtube.jobs.cancel');
        Route::delete('/youtube/jobs/{job}', [YouTubeController::class, 'destroyJob'])->name('api.youtube.jobs.destroy');
    });

    // Signed media thumbnails, audio streams, and range downloads use a dedicated generous rate limit.
    Route::middleware('throttle:media')->prefix('api')->group(function (): void {
        Route::get('/assets/{asset}/download', [AssetController::class, 'download'])->name('api.assets.download');
    });
});
