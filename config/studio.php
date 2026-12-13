<?php

declare(strict_types=1);

return [
    'timezone' => env('APP_TIMEZONE', 'Asia/Jakarta'),

    'credits' => [
        'signup' => (int) env('STUDIO_SIGNUP_CREDITS', 4),
        'extra_render_cost' => (int) env('STUDIO_EXTRA_RENDER_COST', 14),
        'render_guarantee_cost' => (int) env('STUDIO_RENDER_GUARANTEE_COST', 14),
        'image_pro_cost' => (int) env('STUDIO_IMAGE_PRO_COST', 1),
    ],

    'render' => [
        'free_per_day' => (int) env('STUDIO_FREE_RENDERS_PER_DAY', 2),
        'authorize_token_ttl_minutes' => 30,
        'ffmpeg_bin' => env('FFMPEG_BIN', 'ffmpeg'),
    ],

    'autopilot' => [
        'lookahead_hours' => (int) env('AUTOPILOT_LOOKAHEAD_HOURS', 24),
        'max_item_retries' => 2,
    ],

    'keys' => [
        'max_per_provider' => (int) env('STUDIO_MAX_KEYS_PER_PROVIDER', 10),
        'max_rotation_attempts' => 3,
        'cooldown_seconds_429' => 60,
        'cloudflare_rpm_limit' => 6,
    ],

    'batch' => [
        'default_gap_seconds' => (int) env('STUDIO_DEFAULT_GAP_SECONDS', 10),
        'allowed_gap_seconds' => [5, 10, 15, 20],
    ],

    'sessions' => [
        'max_devices' => 5,
    ],

    'storage' => [
        'max_bytes_per_user' => 2 * 1024 * 1024 * 1024, // 2 GB
        'signed_url_ttl_minutes' => 120,
        'trash_retention_days' => 30,
        'drive_retention_days' => (int) env('DRIVE_RETENTION_DAYS', 60),
        'drive_root_folder' => env('DRIVE_ROOT_FOLDER', 'Studio Produksi Backup'),
        'max_upload_bytes' => [
            'image' => 10 * 1024 * 1024,
            'ref' => 5 * 1024 * 1024,
            'audio' => 20 * 1024 * 1024,
            'video' => 100 * 1024 * 1024,
            'logo' => 5 * 1024 * 1024,
        ],
    ],

    'script' => [
        'max_scenes' => 42,
        'min_scenes' => 3,
        'scenes_per_minute' => 1.6,
        'shots_per_scene' => 4,
        'words_per_minute' => 130,
        'batch_size' => 6,
    ],

    'motion' => [
        'max_words' => 380,
        'words_per_minute' => 127,
        'scene_min_ms' => 3000,
        'scene_max_ms' => 7000,
    ],

    'voice' => [
        'max_duration_minutes' => 15,
        'words_per_minute' => 130,
        'max_script_chars' => 15000,
    ],

    'providers' => [
        'gemini_base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'),
        'cloudflare_base_url' => env('CLOUDFLARE_BASE_URL', 'https://api.cloudflare.com/client/v4'),
        'kie_base_url' => env('KIE_BASE_URL', 'https://api.kie.ai'),
        'kie_balance_alert_threshold' => (int) env('KIE_BALANCE_ALERT_THRESHOLD', 50),
    ],

    'niche_guardrails' => [
        'kisah-islami' => 'Gunakan sumber umum yang dikenal luas; jangan mengarang hadis atau ayat Al-Qur\'an; tulis lafal "SAW" mengikuti konvensi; jangan menghukumi atau mengkafirkan pihak mana pun; hindari deskripsi visual wajah nabi atau sahabat (gunakan siluet, cahaya, atau simbol).',
        'kesehatan-gaya-hidup' => 'Sajikan sebagai edukasi kesehatan umum, bukan diagnosis atau resep medis; hindari klaim penyembuhan pasti; sertakan anjuran berkonsultasi dengan tenaga medis profesional.',
        'berita-geopolitik' => 'Jaga nada netral dan berimbang; sebutkan ketidakpastian bila data belum terkonfirmasi; hindari hasutan, ujaran kebencian, dan klaim sepihak.',
        'horor-mistis' => 'Bangun ketegangan melalui atmosfer dan misteri; hindari kekerasan grafis atau gore eksplisit.',
        'dongeng-anak' => 'Pastikan konten ramah anak, imajinatif, bebas kekerasan, dan memiliki pesan moral yang jelas.',
        'bisnis-keuangan' => 'Sajikan sebagai studi kasus atau edukasi; bukan nasihat investasi atau keuangan pribadi; hindari janji keuntungan pasti.',
    ],

    'niche_prompts' => [
        'sejarah-peradaban' => 'Fokus pada konteks sejarah yang akurat, dramatisasi sinematik berbasis fakta, dan pelajaran peradaban.',
        'misteri-investigasi' => 'Gunakan alur investigatif yang terstruktur: kronologi, temuan fakta, teori utama, tanpa mengarang bukti palsu.',
        'horor-mistis' => 'Bangun suasana mencekam secara atmosferik dengan penceritaan bertahap dan penutup berkesan.',
        'kisah-islami' => 'Sampaikan dengan bahasa santun, penuh hikmah, menyejukkan hati, serta menghormati adab penyebutan tokoh mulia.',
        'sains-modern' => 'Jelaskan konsep ilmiah kompleks dengan analogi sederhana yang akurat dan mudah dipahami penonton umum.',
        'psikologi-selfdev' => 'Berikan wawasan psikologi praktis dengan contoh keseharian yang relevan dan langkah refleksi.',
        'bisnis-keuangan' => 'Bedah strategi, dinamika pasar, dan keputusan bisnis secara analitis dan objektif.',
        'kesehatan-gaya-hidup' => 'Fokus pada kebiasaan sehat sehari-hari berbasis edukasi sains populer dengan bahasa yang tenang dan jelas.',
        'berita-geopolitik' => 'Uraikan latar belakang, kepentingan para pihak, dan dampak strategis secara objektif dan berimbang.',
        'biografi-tokoh' => 'Soroti titik balik kehidupan, perjuangan menghadapi rintangan, dan warisan karya tokoh.',
        'drama-dracin' => 'Bangun konflik emosional yang kuat, karakter kontras, dan alur pembalikan situasi yang memikat.',
        'dongeng-anak' => 'Gunakan bahasa hangat, imajinatif, ritme cerita ringan, dan nilai moral positif untuk anak.',
        'budaya-nusantara' => 'Angkat kekayaan tradisi, filosofi lokal, dan warisan budaya Nusantara dengan rasa hormat.',
        'nilai-kehidupan' => 'Tulis narasi reflektif yang menyentuh hati dengan pesan kebijaksanaan lintas generasi.',
        'hewan-satwa' => 'Gabungkan fakta perilaku satwa yang menarik dengan kisah hubungan manusia dan alam.',
        'olahraga-epik' => 'Tonjolkan ketegangan pertandingan, taktik, dan mentalitas juang atlet secara sinematik.',
    ],
];
