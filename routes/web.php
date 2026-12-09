<?php

declare(strict_types=1);

use App\Http\Controllers\Admin\AdminController;
use App\Http\Controllers\AssetController;
use App\Http\Controllers\Auth\GoogleAuthController;
use App\Http\Controllers\Autopilot\AutopilotController;
use App\Http\Controllers\Batch\BatchController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\Credit\CreditController;
use App\Http\Controllers\JobStatusController;
use App\Http\Controllers\Key\ApiKeyController;
use App\Http\Controllers\Motion\MotionController;
use App\Http\Controllers\PreferenceController;
use App\Http\Controllers\PrivacyController;
use App\Http\Controllers\Project\MergerController;
use App\Http\Controllers\Project\ProjectController;
use App\Http\Controllers\Project\VideoAiController;
use App\Http\Controllers\Render\RenderController;
use App\Http\Controllers\Scene\SceneController;
use App\Http\Controllers\Shot\ShotController;
use App\Http\Controllers\Storage\GoogleDriveController;
use App\Http\Controllers\Topup\MidtransWebhookController;
use App\Http\Controllers\Topup\TopupController;
use App\Http\Controllers\Visualizer\VisualizerController;
use App\Http\Controllers\Voice\VoiceStudioController;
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

Route::middleware(['auth', 'banned', 'device.session'])->group(function (): void {
    Route::get('/dashboard', function () {
        return Inertia::render('Dashboard');
    })->name('dashboard');

    Route::get('/motion/{project}', [MotionController::class, 'show'])->name('motion.show');
    Route::get('/voice/{project}', [VoiceStudioController::class, 'show'])->name('voice.show');
    Route::get('/visualizer/{project}', [VisualizerController::class, 'show'])->name('visualizer.show');
    Route::get('/autopilot', [AutopilotController::class, 'index'])->name('autopilot.index');
    Route::get('/auth/google-drive/redirect', [GoogleDriveController::class, 'redirect'])->name('auth.google_drive.redirect');
    Route::get('/auth/google-drive/callback', [GoogleDriveController::class, 'callback'])->name('auth.google_drive.callback');
    Route::get('/projects', [ProjectController::class, 'page'])->name('projects.page');
    Route::get('/projects/{project}/storyboard', [VideoAiController::class, 'storyboard'])->name('projects.storyboard');
    Route::get('/projects/{project}/merger', [MergerController::class, 'show'])->name('projects.merger');

    Route::middleware('admin')->prefix('admin')->group(function (): void {
        Route::get('/', [AdminController::class, 'index'])->name('admin.index');
        Route::put('/users/{user}', [AdminController::class, 'updateUser'])->name('admin.users.update');
        Route::delete('/users/{user}', [AdminController::class, 'destroyUser'])->name('admin.users.destroy');
        Route::post('/users/{user}/ban', [AdminController::class, 'toggleBan'])->name('admin.users.ban');
        Route::post('/users/{user}/credits', [AdminController::class, 'adjustCredits'])->name('admin.users.credits');
        Route::post('/models/{aiModel}/toggle', [AdminController::class, 'toggleModel'])->name('admin.models.toggle');
        Route::post('/announcements', [AdminController::class, 'createAnnouncement'])->name('admin.announcements.store');
        Route::post('/settings', [AdminController::class, 'updateSetting'])->name('admin.settings.update');
        Route::post('/feature-flag', [AdminController::class, 'toggleFeatureFlag'])->name('admin.feature_flag');
        Route::get('/gateway/wa-status', [AdminController::class, 'waDeviceStatus'])->name('admin.gateway.wa_status');
        Route::post('/gateway/test-email', [AdminController::class, 'testEmail'])->name('admin.gateway.test_email');
        Route::post('/gateway/test-wa', [AdminController::class, 'testWa'])->name('admin.gateway.test_wa');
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
        });

        Route::put('/projects/{project}/visualizer/state', [VisualizerController::class, 'saveState'])
            ->name('api.visualizer.state');
        Route::post('/projects/{project}/visualizer/audio', [VisualizerController::class, 'uploadAudio'])
            ->name('api.visualizer.audio');
        Route::post('/projects/{project}/visualizer/media', [VisualizerController::class, 'uploadMedia'])
            ->name('api.visualizer.media');
        Route::post('/projects/{project}/visualizer/logo', [VisualizerController::class, 'uploadLogo'])
            ->name('api.visualizer.logo');

        Route::post('/projects/{project}/character-dna', [VideoAiController::class, 'saveCharacterDna'])
            ->name('api.projects.character_dna');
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
        Route::get('/assets/{asset}/download', [AssetController::class, 'download'])->name('api.assets.download');

        Route::get('/account/export', [PrivacyController::class, 'exportData'])->name('api.account.export');
        Route::post('/account/phone-wa', [PreferenceController::class, 'updatePhoneWa'])->name('api.account.phone_wa');
        Route::delete('/account', [PrivacyController::class, 'deleteAccount'])->name('api.account.delete');

        Route::get('/autopilot/schedules', [AutopilotController::class, 'list'])->name('api.autopilot.list');
        Route::post('/autopilot/topics', [AutopilotController::class, 'generateTopics'])
            ->middleware('throttle:generate')
            ->name('api.autopilot.topics');
        Route::post('/autopilot/schedules', [AutopilotController::class, 'store'])->name('api.autopilot.store');
        Route::post('/autopilot/schedules/{schedule}/run-now', [AutopilotController::class, 'runNow'])->name('api.autopilot.run_now');
        Route::post('/autopilot/schedules/{schedule}/toggle', [AutopilotController::class, 'toggle'])->name('api.autopilot.toggle');
        Route::delete('/autopilot/schedules/{schedule}', [AutopilotController::class, 'destroy'])->name('api.autopilot.destroy');
        Route::post('/autopilot/items/{item}/approve-render', [AutopilotController::class, 'approveRender'])->name('api.autopilot.items.approve');
        Route::post('/autopilot/items/{item}/retry', [AutopilotController::class, 'retryItem'])->name('api.autopilot.items.retry');
        Route::post('/autopilot/items/{item}/cancel', [AutopilotController::class, 'cancelItem'])->name('api.autopilot.items.cancel');

        Route::patch('/drive/settings', [GoogleDriveController::class, 'updateSettings'])->name('api.drive.settings');
        Route::post('/drive/backup-now', [GoogleDriveController::class, 'backupNow'])->name('api.drive.backup_now');
        Route::post('/drive/purge-now', [GoogleDriveController::class, 'purgeNow'])->name('api.drive.purge_now');
        Route::delete('/drive/disconnect', [GoogleDriveController::class, 'disconnect'])->name('api.drive.disconnect');
        Route::post('/assets/{asset}/restore-drive', [GoogleDriveController::class, 'restoreAsset'])->name('api.assets.restore_drive');
    });
});
