<?php

declare(strict_types=1);

use App\Enums\ApiKeyProvider;
use App\Models\Niche;
use App\Models\Project;
use App\Models\User;
use App\Models\VideoSeries;
use App\Services\Keys\ApiKeyService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Http;

it('creates a custom-length 12-part video series in batches, appends parts, locks character DNA across parts, generates script with continuity, and enforces 403 ownership', function () {
    $this->seed(DatabaseSeeder::class);

    $capturedPrompts = [];
    Http::fake([
        'https://generativelanguage.googleapis.com/v1beta/models?*' => Http::response(['models' => []], 200),
        'https://generativelanguage.googleapis.com/v1beta/models/*:generateContent*' => function ($request) use (&$capturedPrompts) {
            $body = $request->data();
            $systemText = (string) ($body['systemInstruction']['parts'][0]['text'] ?? '');
            $userText = (string) ($body['contents'][0]['parts'][0]['text'] ?? '');
            $capturedPrompts[] = ['system' => $systemText, 'user' => $userText];

            if (str_contains($userText, 'batch ini membuat Part 1 s/d Part 10')) {
                $episodes = [];
                for ($p = 1; $p <= 10; $p++) {
                    $episodes[] = [
                        'part' => $p,
                        'title' => "Jejak Misteri Bab {$p}",
                        'summary' => "Ringkasan kronologis bagian {$p} mengungkap petunjuk baru.",
                        'hook' => "Tahukah kamu rahasia di balik petunjuk ke-{$p}?",
                        'cliffhanger' => "Apa yang menanti di balik pintu ke-".($p + 1).'?',
                    ];
                }

                return Http::response([
                    'candidates' => [[
                        'content' => ['parts' => [['text' => json_encode([
                            'character_name' => 'Detektif Arka',
                            'character_visual_summary' => 'Pria Indonesia 32 tahun berjaket cokelat tua',
                            'episodes' => $episodes,
                        ])]]],
                    ]],
                ], 200);
            }

            if (str_contains($userText, 'batch ini membuat Part 11 s/d Part 12')) {
                return Http::response([
                    'candidates' => [[
                        'content' => ['parts' => [['text' => json_encode([
                            'episodes' => [
                                [
                                    'part' => 11,
                                    'title' => 'Konfrontasi Arsip',
                                    'summary' => 'Petunjuk dari part 10 membawa Arka ke ruang arsip rahasia.',
                                    'hook' => 'Semua rekaman ternyata dipalsukan sejak awal.',
                                    'cliffhanger' => 'Satu nama muncul sebagai dalang utama.',
                                ],
                                [
                                    'part' => 12,
                                    'title' => 'Pengungkapan Akhir',
                                    'summary' => 'Misteri kapal dan arsip akhirnya terpecahkan tuntas.',
                                    'hook' => 'Inilah kebenaran yang selama ini disembunyikan.',
                                    'cliffhanger' => 'Akhir dari investigasi musim pertama.',
                                ],
                            ],
                        ])]]],
                    ]],
                ], 200);
            }

            if (str_contains($userText, 'batch ini membuat Part 13 s/d Part 14')) {
                return Http::response([
                    'candidates' => [[
                        'content' => ['parts' => [['text' => json_encode([
                            'episodes' => [
                                [
                                    'part' => 13,
                                    'title' => 'Epilog Surat Rahasia',
                                    'summary' => 'Sebuah surat muncul setelah investigasi berakhir.',
                                    'hook' => 'Ternyata kasus ini belum benar-benar tutup.',
                                    'cliffhanger' => 'Arka berangkat menuju pelabuhan utara.',
                                ],
                                [
                                    'part' => 14,
                                    'title' => 'Pelabuhan Utara',
                                    'summary' => 'Menelusuri jejak saksi kunci yang menghilang.',
                                    'hook' => 'Saksi terakhir akhirnya bersuara.',
                                    'cliffhanger' => 'Penutup musim kedua.',
                                ],
                            ],
                        ])]]],
                    ]],
                ], 200);
            }

            if (str_contains($systemText, 'pakar SEO YouTube')) {
                return Http::response([
                    'candidates' => [[
                        'content' => ['parts' => [['text' => json_encode([
                            'titles' => ['Misteri Pelabuhan Part 2', 'Arsip Rahasia', 'Investigasi Arka'],
                            'description' => 'Kelanjutan investigasi Part 2.',
                            'hashtags' => ['#misteri', '#investigasi'],
                            'thumbnail_prompt' => 'cinematic mystery archive',
                        ])]]],
                    ]],
                ], 200);
            }

            // GenerateScriptJob prompt response
            return Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => json_encode([
                        'scenes' => [
                            [
                                'index' => 1,
                                'title' => 'Adegan Pembuka Part',
                                'narration' => 'Detektif Arka membuka berkas investigasi lanjutan di meja kerja.',
                                'shots' => [
                                    [
                                        'title' => 'Shot 1',
                                        'visual_prompt' => 'medium shot detective inspecting old maritime files on wooden desk',
                                    ],
                                    [
                                        'title' => 'Shot 2',
                                        'visual_prompt' => 'close up detective hands opening old paper folder',
                                    ],
                                    [
                                        'title' => 'Shot 3',
                                        'visual_prompt' => 'over the shoulder shot dusty harbor map on table',
                                    ],
                                    [
                                        'title' => 'Shot 4',
                                        'visual_prompt' => 'wide shot moody lamp-lit detective office night',
                                    ],
                                ],
                            ],
                        ],
                    ])]]],
                ]],
            ], 200);
        },
    ]);

    /** @var User $owner */
    $owner = User::factory()->create();
    /** @var User $stranger */
    $stranger = User::factory()->create();

    app(ApiKeyService::class)->store($owner, ApiKeyProvider::Gemini, ['api_key' => 'AIzaSyFakeSeriesTestKey123456789']);
    $niche = Niche::query()->firstOrFail();
    $voice = \App\Models\Voice::query()->firstOrFail();

    // 1. Create custom 12-part series (tests batch 1-10 + batch 11-12)
    $createRes = $this->actingAs($owner)->postJson('/api/series', [
        'niche_slug' => $niche->slug,
        'voice_id' => $voice->id,
        'title' => 'Misteri Arsip Pelabuhan',
        'topic' => 'Investigasi kapal hilang beserta arsip pengadilan yang tersembunyi.',
        'source_angles' => [
            ['title' => 'Angle Hukum', 'perspective' => 'Arsip pengadilan rahasia', 'hook' => 'Mengapa dokumennya hilang?'],
            ['title' => 'Angle Psikologi', 'perspective' => 'Kepanikan kru kapal', 'hook' => 'Apa yang tertulis di logbook?'],
            ['title' => 'Angle Sains', 'perspective' => 'Fenomena laut ekstrem', 'hook' => 'Fakta ilmiah di balik gelombang.'],
        ],
        'language_code' => 'id',
        'aspect_ratio' => '16:9',
        'episode_count' => 12,
        'duration_per_episode' => 3,
        'auto_generate_outline' => true,
    ]);

    $createRes->assertStatus(201);
    $seriesUuid = $createRes->json('series.uuid');
    expect($seriesUuid)->not->toBeEmpty();
    expect($createRes->json('series.episode_count'))->toBe(12);
    expect($createRes->json('episodes'))->toHaveCount(12);

    $series = VideoSeries::query()->where('uuid', $seriesUuid)->firstOrFail();
    expect($series->projects()->count())->toBe(12);

    // 2. Extend series dynamically from 12 to 14 parts (+2)
    $appendRes = $this->actingAs($owner)->postJson("/api/series/{$seriesUuid}/append", [
        'additional_count' => 2,
    ]);
    $appendRes->assertOk();
    expect($appendRes->json('series.episode_count'))->toBe(14);
    expect($appendRes->json('episodes'))->toHaveCount(14);

    // 3. Save shared Character DNA across all 14 parts
    $dnaRes = $this->actingAs($owner)->postJson("/api/series/{$seriesUuid}/character-dna", [
        'name' => 'Detektif Arka',
        'age_gender' => 'Pria 32 tahun',
        'face_hair' => 'kulit sawo matang, rambut pendek',
        'clothing' => 'jaket cokelat gelap',
    ]);
    $dnaRes->assertOk();

    $part2Project = Project::query()
        ->where('video_series_id', $series->id)
        ->where('series_part_number', 2)
        ->firstOrFail();
    expect($part2Project->character_dna['name'] ?? null)->toBe('Detektif Arka');
    expect($part2Project->chosen_angle['series_context']['part'] ?? null)->toBe(2);
    expect($part2Project->chosen_angle['series_context']['total_parts'] ?? null)->toBe(14);

    // 4. Generate script for Part 2 with continuity + Character Lock injection
    config(['queue.default' => 'sync']);
    $buildRes = $this->actingAs($owner)->postJson("/api/series/{$seriesUuid}/episodes", [
        'part_numbers' => [2],
    ]);
    $buildRes->assertOk();
    expect($buildRes->json('queued_count'))->toBe(1);

    $scriptJob = \App\Models\GenerationJob::query()->where('uuid', $buildRes->json('jobs.0.uuid'))->firstOrFail();
    expect($scriptJob->error_message)->toBeNull();
    expect($scriptJob->status->value)->toBe('succeeded');

    $part2Project->refresh()->load('scenes.shots');
    expect($part2Project->scenes)->toHaveCount(1);
    $firstShotPrompt = (string) ($part2Project->scenes->first()->shots->first()->image_prompt ?? '');
    expect($firstShotPrompt)->toContain('[CHARACTER LOCK:');
    expect($firstShotPrompt)->toContain('Detektif Arka');

    // Verify GenerateScriptJob system prompt received sequential continuity context
    $scriptPrompt = collect($capturedPrompts)->first(
        fn (array $p): bool => str_contains($p['system'] ?? '', 'Penulis naskah dokumenter'),
    );
    expect($scriptPrompt['system'] ?? '')->toContain('Part 2 dari 14');
    expect($scriptPrompt['system'] ?? '')->toContain('Jejak Misteri Bab 1');

    // 5. Verify Inertia series pages render & cross-user receives 403
    $this->actingAs($owner)->get('/series')->assertOk();
    $this->actingAs($owner)->get("/series/{$seriesUuid}")->assertOk();
    $this->actingAs($stranger)->get("/series/{$seriesUuid}")->assertStatus(403);
    $this->actingAs($stranger)->postJson("/api/series/{$seriesUuid}/episodes", ['part_numbers' => [1]])->assertStatus(403);
    $this->actingAs($stranger)->deleteJson("/api/series/{$seriesUuid}")->assertStatus(403);
});
