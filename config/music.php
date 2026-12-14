<?php

declare(strict_types=1);

return [
    'enabled' => (bool) env('MUSIC_AI_ENABLED', true),

    'mugen' => [
        'base_url' => rtrim((string) env('MUGEN_BASE_URL', 'https://mugen.dinogreen.id'), '/'),
        'api_key' => (string) env('MUGEN_API_KEY', ''),
        'max_parallel' => max(1, min(2, (int) env('MUGEN_MAX_PARALLEL', 2))),
        'poll_interval_seconds' => max(4, (int) env('MUGEN_POLL_INTERVAL', 8)),
        'timeout_minutes' => max(5, (int) env('MUGEN_TASK_TIMEOUT_MINUTES', 20)),
        'http_timeout_seconds' => 30,
        'download_timeout_seconds' => (int) env('MUGEN_DOWNLOAD_TIMEOUT', 300),
        'file_retention_days' => 2,
    ],

    'pricing' => [
        'credit_cost' => max(1, (int) env('MUSIC_CREDIT_COST', 2)),
        'mugen_cost_per_generate_idr' => max(0, (int) env('MUGEN_COST_PER_GENERATE_IDR', 1500)),
        'free_trial' => (bool) env('MUSIC_FREE_TRIAL', false),
    ],

    'limits' => [
        'prompt_max' => 2000,
        'lyrics_max' => 5000,
        'styles_max' => 1900,
        'title_max' => 100,
        'min_album_tracks' => 2,
        'max_album_tracks' => 20,
    ],

    'ffmpeg' => [
        'crossfade_seconds' => 2.0,
        'loudnorm_target' => -14,
        'bgm_duck_threshold' => 0.08,
        'bgm_duck_ratio' => 4.0,
    ],

    'default_presets' => [
        [
            'name' => 'Pop Balada Hangat',
            'styles' => 'warm acoustic piano, gentle strings, heartfelt Indonesian pop ballad, emotional vocal, 76 bpm, clean studio mix',
            'description' => 'Cocok untuk lagu cinta, refleksi, dan soundtrack cerita drama',
            'is_instrumental_default' => false,
            'sort_order' => 1,
        ],
        [
            'name' => 'Lo-Fi Chillhop Fokus',
            'styles' => 'lofi hip hop beat, dusty vinyl crackle, warm rhodes piano, mellow upright bass, soft chillhop drums, 78 bpm',
            'description' => 'Musik latar belajar, podcast, atau vlog santai',
            'is_instrumental_default' => true,
            'sort_order' => 2,
        ],
        [
            'name' => 'Cinematic Epic Trailer',
            'styles' => 'epic orchestral strings, deep brass swells, taiko percussion, uplifting cinematic score, dramatic buildup, 110 bpm',
            'description' => 'Cocok untuk video motivasi, dokumenter, dan trailer film pendek',
            'is_instrumental_default' => true,
            'sort_order' => 3,
        ],
        [
            'name' => 'Religi Akustik Syahdu',
            'styles' => 'serene oud and nylon guitar, warm frame drum percussion, spiritual acoustic nasheed, peaceful ambient pad, 82 bpm',
            'description' => 'Nuansa dakwah, doa, atau video hikmah yang menenangkan',
            'is_instrumental_default' => false,
            'sort_order' => 4,
        ],
        [
            'name' => 'Indie Folk Senja',
            'styles' => 'indie folk acoustic guitar fingerpicking, warm cello, airy male and female harmony, nostalgic sunset mood, 92 bpm',
            'description' => 'Nuansa perjalanan, puisi visual, dan album cerita senja',
            'is_instrumental_default' => false,
            'sort_order' => 5,
        ],
        [
            'name' => 'Synthwave Retro Malam',
            'styles' => '80s synthwave, lush analog synth pads, punchy retro drum machine, neon night drive atmosphere, 108 bpm',
            'description' => 'Konsep visual futuristik, gaming, atau cityscape malam',
            'is_instrumental_default' => true,
            'sort_order' => 6,
        ],
    ],

    'default_blocklist' => [
        ['term' => 'taylorswift', 'type' => 'artist', 'action' => 'block'],
        ['term' => 'taylor swift', 'type' => 'artist', 'action' => 'block'],
        ['term' => 'ed sheeran', 'type' => 'artist', 'action' => 'block'],
        ['term' => 'billie eilish', 'type' => 'artist', 'action' => 'block'],
        ['term' => 'justin bieber', 'type' => 'artist', 'action' => 'block'],
        ['term' => 'ariana grande', 'type' => 'artist', 'action' => 'block'],
        ['term' => 'bruno mars', 'type' => 'artist', 'action' => 'block'],
        ['term' => 'tulus', 'type' => 'artist', 'action' => 'block'],
        ['term' => 'dewa 19', 'type' => 'artist', 'action' => 'block'],
        ['term' => 'sheila on 7', 'type' => 'artist', 'action' => 'block'],
        ['term' => 'raisa', 'type' => 'artist', 'action' => 'block'],
        ['term' => 'noah', 'type' => 'artist', 'action' => 'block'],
        ['term' => 'nsfw', 'type' => 'nsfw', 'action' => 'block'],
        ['term' => 'explicit sex', 'type' => 'nsfw', 'action' => 'block'],
        ['term' => 'pornography', 'type' => 'nsfw', 'action' => 'block'],
    ],
];
