<?php

declare(strict_types=1);

use App\Enums\ApiKeyProvider;
use App\Models\Project;
use App\Models\User;
use App\Services\Ad\AdStudioService;
use App\Services\Keys\ApiKeyService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;

function makeAdTestPngBytes(): string
{
    $im = imagecreatetruecolor(120, 120);
    ob_start();
    imagepng($im);
    $bytes = (string) ob_get_clean();
    imagedestroy($im);

    return $bytes;
}

it('creates multi-product Ad Studio projects, switches presets, uploads logo/product/multi-product photos, generates AI beat sheet & image, and enforces ownership', function () {
    $this->seed(DatabaseSeeder::class);

    $pngBytes = makeAdTestPngBytes();

    Http::fake([
        'https://generativelanguage.googleapis.com/v1beta/models?*' => Http::response(['models' => []], 200),
        'https://api.cloudflare.com/client/v4/user/tokens/verify' => Http::response(['success' => true], 200),
        'https://api.cloudflare.com/client/v4/accounts/*/ai/run/*' => Http::response($pngBytes, 200, ['Content-Type' => 'image/png']),
        'https://generativelanguage.googleapis.com/v1beta/models/*:generateContent*' => Http::response([
            'candidates' => [[
                'content' => ['parts' => [['text' => json_encode([
                    'brand_name' => 'JAS NUSANTARA',
                    'tagline' => 'Elegan Setiap Hari.',
                    'cta_text' => 'Pesan Sekarang via WhatsApp',
                    'stage_bg' => '#0B0908',
                    'accent_color' => '#EAB308',
                    'bpm' => 92,
                    'music_mood' => 'fashion_piano',
                    'beats' => [
                        [
                            'id' => 'S1',
                            'start_sec' => 0.0,
                            'end_sec' => 2.5,
                            'layout' => 'logo_intro',
                            'callout_title' => 'JAS NUSANTARA',
                            'callout_subtitle' => 'Koleksi Baru 2026',
                            'sfx' => 'whoosh',
                            'accent_line_mode' => 'circle_logo',
                            'image_prompt' => 'Luxury dark fashion stage',
                        ],
                        [
                            'id' => 'S2',
                            'start_sec' => 2.5,
                            'end_sec' => 6.0,
                            'layout' => 'product_hero',
                            'callout_title' => 'Potongan Slim-Fit.',
                            'callout_subtitle' => 'Wol premium anti kusut.',
                            'price_badge' => 'Rp 790rb',
                            'old_price' => 'Rp 1,2jt',
                            'sfx' => 'bass_drop',
                            'accent_line_mode' => 'spotlight_ring',
                            'image_prompt' => 'Tailored charcoal blazer on dark studio pedestal',
                        ],
                        [
                            'id' => 'S3',
                            'start_sec' => 6.0,
                            'end_sec' => 10.0,
                            'layout' => 'tagline_endcard',
                            'callout_title' => 'Elegan Setiap Hari.',
                            'callout_subtitle' => 'Gratis Ongkir & Tukar Ukuran',
                            'sfx' => 'chime',
                            'accent_line_mode' => 'underline',
                            'image_prompt' => 'Dark luxury runway light beam',
                        ],
                    ],
                ])]]],
            ]],
        ], 200),
    ]);

    $user = User::factory()->create();
    $other = User::factory()->create();
    $keys = app(ApiKeyService::class);
    $keys->store($user, ApiKeyProvider::Gemini, ['api_key' => 'AIzaSyFakeAdTestKey1234567890']);
    $keys->store($user, ApiKeyProvider::Cloudflare, ['account_id' => 'cf-acc-12345', 'api_token' => 'cf-tok-1234567890']);

    // 1. Create Ad project via Dashboard API
    $createRes = $this->actingAs($user)->postJson('/api/projects', [
        'type' => 'ad',
        'title' => 'Jas Nusantara',
        'ad_category' => 'fashion',
        'aspect_ratio' => '9:16',
    ])->assertCreated()
        ->assertJsonPath('project.type', 'ad');

    $uuid = (string) $createRes->json('project.uuid');

    // 2. Open Ad Studio Inertia page
    $this->actingAs($user)->get("/ad/{$uuid}")->assertOk();

    // Non-owner blocked
    $this->actingAs($other)->get("/ad/{$uuid}")->assertForbidden();
    $this->actingAs($other)->postJson("/api/projects/{$uuid}/ad/preset", ['category' => 'food'])->assertForbidden();

    // 3. Switch preset across categories (food, catalog, app, unboxing)
    foreach (AdStudioService::CATEGORIES as $cat) {
        $this->actingAs($user)->postJson("/api/projects/{$uuid}/ad/preset", ['category' => $cat])
            ->assertOk()
            ->assertJsonPath('ad_state.category', $cat);
    }

    // 4. Upload Logo, Beat Photo, and Multi-Product Secondary Photo
    $logoFile = UploadedFile::fake()->image('brand_logo.png', 200, 200);
    $this->actingAs($user)->post("/api/projects/{$uuid}/ad/upload", [
        'role' => 'logo',
        'file' => $logoFile,
    ])->assertCreated()->assertJsonPath('is_video', false);

    $prodFile = UploadedFile::fake()->image('sepatu_hero.png', 400, 400);
    $this->actingAs($user)->post("/api/projects/{$uuid}/ad/upload", [
        'role' => 'beat_media',
        'beat_index' => 1,
        'file' => $prodFile,
    ])->assertCreated();

    $secFile = UploadedFile::fake()->image('tas_kulit.png', 400, 400);
    $this->actingAs($user)->post("/api/projects/{$uuid}/ad/upload", [
        'role' => 'beat_secondary',
        'beat_index' => 5,
        'file' => $secFile,
    ])->assertCreated();

    // 5. Generate AI Beat Sheet with Gemini (preserves beat[1] uploaded media!)
    $this->actingAs($user)->postJson("/api/projects/{$uuid}/ad/beat-sheet", [
        'category' => 'fashion',
        'brand_name' => 'JAS NUSANTARA',
        'tagline' => 'Elegan Setiap Hari.',
        'cta_text' => 'Pesan Sekarang via WhatsApp',
        'product_brief' => 'Jas slim-fit wol premium dengan promo diskon launching dan garansi tukar ukuran.',
        'duration_sec' => 15,
        'language_code' => 'id',
    ])->assertOk()
        ->assertJsonPath('ad_state.brand_name', 'JAS NUSANTARA')
        ->assertJsonPath('ad_state.beats.0.layout', 'logo_intro')
        ->assertJsonPath('ad_state.beats.1.price_badge', 'Rp 790rb');

    // Beat 1 should preserve previously uploaded media_asset_uuid!
    $project = Project::query()->where('uuid', $uuid)->firstOrFail();
    expect($project->render_settings['ad_state']['beats'][1]['media_asset_uuid'])->not->toBeNull();

    // 6. Generate AI Image for Beat 2
    $this->actingAs($user)->postJson("/api/projects/{$uuid}/ad/beats/2/image", [
        'prompt' => 'Luxury dark runway lighting backdrop',
    ])->assertCreated()
        ->assertJsonPath('ad_state.beats.2.media_is_video', false);

    // 7. Save custom beat state
    $state = $project->fresh()->render_settings['ad_state'];
    $state['beats'][0]['callout_title'] = 'DISKON 50%';
    $this->actingAs($user)->putJson("/api/projects/{$uuid}/ad/state", [
        'title' => 'Iklan Jas Revisi',
        'aspect_ratio' => '16:9',
        'state' => $state,
    ])->assertOk()
        ->assertJsonPath('title', 'Iklan Jas Revisi')
        ->assertJsonPath('ad_state.beats.0.callout_title', 'DISKON 50%');
});
