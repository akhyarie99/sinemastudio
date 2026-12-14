<?php

declare(strict_types=1);

namespace App\Services\Ad;

use App\Enums\ApiKeyProvider;
use App\Exceptions\ProviderKeyException;
use App\Models\User;
use App\Models\UserApiKey;
use App\Providers\Ai\Contracts\TextProvider;
use App\Services\Keys\KeyPool;
use Illuminate\Support\Str;

final class AdStudioService
{
    public const CATEGORIES = ['app', 'unboxing', 'fashion', 'food', 'catalog'];

    public const LAYOUTS = [
        'logo_intro',
        'app_phone_mockup',
        'product_hero',
        'detail_callout',
        'unboxing_reveal',
        'multi_product_showcase',
        'testimonial_badge',
        'tagline_endcard',
    ];

    public const SFX_KINDS = ['none', 'tap', 'type', 'whoosh', 'radar', 'chime', 'bass_drop'];

    public const LINE_MODES = ['circle_logo', 'draw_route', 'spotlight_ring', 'pointer', 'underline'];

    public function __construct(
        private readonly KeyPool $keyPool,
        private readonly TextProvider $textProvider,
    ) {
    }

    /**
     * Build a normalized Ad Studio state merged with category preset defaults.
     *
     * @param  array<string, mixed>|null  $overrides
     * @return array<string, mixed>
     */
    public static function defaultState(?array $overrides = null, ?string $category = null): array
    {
        $cat = in_array($category ?? ($overrides['category'] ?? 'unboxing'), self::CATEGORIES, true)
            ? (string) ($category ?? ($overrides['category'] ?? 'unboxing'))
            : 'unboxing';

        $presets = self::presets();
        $base = $presets[$cat] ?? $presets['unboxing'];

        $merged = array_merge($base, $overrides ?? []);
        $merged['category'] = $cat;
        $merged['duration_sec'] = max(10, min(45, (int) ($merged['duration_sec'] ?? 20)));
        $merged['bpm'] = max(70, min(140, (int) ($merged['bpm'] ?? 96)));
        $merged['sfx_enabled'] = (bool) ($merged['sfx_enabled'] ?? true);
        $merged['motion_blur'] = (bool) ($merged['motion_blur'] ?? false);

        if (! is_array($merged['beats'] ?? null) || $merged['beats'] === []) {
            $merged['beats'] = $base['beats'];
        } else {
            $merged['beats'] = self::normalizeBeats($merged['beats']);
        }

        return $merged;
    }

    /**
     * Multi-category spec-ad preset templates with per-second beat sheets.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function presets(): array
    {
        return [
            'unboxing' => [
                'category' => 'unboxing',
                'brand_name' => 'AURA KICKS',
                'tagline' => 'Langkah Ringan, Gaya Maksimal.',
                'cta_text' => 'Order Sekarang · Promo Launching',
                'product_brief' => 'Iklan unboxing sepatu sneakers premium ringan dan breathable untuk aktivitas harian.',
                'stage_bg' => '#08070F',
                'accent_color' => '#F59E0B',
                'text_color' => '#F8FAFC',
                'logo_asset_uuid' => null,
                'duration_sec' => 20,
                'bpm' => 102,
                'music_mood' => 'unboxing_pulse',
                'sfx_enabled' => true,
                'motion_blur' => false,
                'beats' => [
                    self::makeBeat('S1', 0.0, 2.2, 'logo_intro', 'AURA KICKS', 'Koleksi Edisi Baru', '', '', 'Titik cahaya membentuk logo', 50, 50, 1.0, 'whoosh', 'circle_logo', 'Minimalist dark luxury product podium with warm golden rim lighting, clean studio backdrop'),
                    self::makeBeat('S2', 2.2, 4.8, 'unboxing_reveal', 'Siap dibuka?', 'Kemasan eksklusif langsung dari pabrik.', '', '', 'Unboxing paket', 50, 52, 1.15, 'bass_drop', 'spotlight_ring', 'Luxury matte black sneaker box opening with warm golden volumetric light beam in dark studio, photorealistic commercial photography'),
                    self::makeBeat('S3', 4.8, 7.8, 'product_hero', 'Ringan di setiap langkah.', 'Upper knit sejuk & empuk.', 'Rp 349rb', 'Rp 599rb', 'Spotlight produk utama', 50, 50, 1.12, 'whoosh', 'spotlight_ring', 'Sleek modern running sneaker floating at three-quarter angle on dark obsidian stage with golden rim light, ultra sharp commercial product shot'),
                    self::makeBeat('S4', 7.8, 10.4, 'detail_callout', 'Jahitan presisi.', 'Mesh breathable anti gerah seharian.', '', '', 'Zoom detail upper', 42, 44, 1.65, 'tap', 'pointer', 'Macro close-up of breathable woven sneaker mesh texture and clean stitching with warm studio lighting'),
                    self::makeBeat('S5', 10.4, 13.0, 'detail_callout', 'Sol ekstra empuk.', 'Bantalan foam meredam benturan.', '', '', 'Zoom bantalan sol', 62, 72, 1.7, 'tap', 'pointer', 'Close-up macro shot of sculpted white and amber cushioned sneaker midsole with dramatic studio lighting'),
                    self::makeBeat('S6', 13.0, 15.6, 'multi_product_showcase', '3 Warna Favorit.', 'Hitam Obsidian · Cream · Sage', 'Bundle 2 Pasang Hemat 20%', '', 'Showcase varian', 50, 50, 1.05, 'type', 'draw_route', 'Three stylish modern sneakers in black, cream, and sage green arranged on dark studio display shelf'),
                    self::makeBeat('S7', 15.6, 17.8, 'testimonial_badge', '4.9 / 5.0 Terjual 2.400+', '"Nyaman banget dipakai jalan seharian!"', '', '', 'Notifikasi ulasan pembeli', 50, 50, 1.0, 'chime', 'spotlight_ring', 'Happy customer walking in modern sneakers on clean city pavement at golden hour, cinematic lifestyle'),
                    self::makeBeat('S8', 17.8, 20.0, 'tagline_endcard', 'Langkah Ringan, Gaya Maksimal.', 'Stok terbatas hari ini.', 'Diskon 40%', '', 'End card + CTA', 50, 50, 1.0, 'whoosh', 'underline', 'Dark luxury studio backdrop with subtle golden dust particles'),
                ],
            ],
            'fashion' => [
                'category' => 'fashion',
                'brand_name' => 'ATELIER NUSANTARA',
                'tagline' => 'Potongan Rapi, Percaya Diri.',
                'cta_text' => 'Pesan Ukuranmu Sekarang',
                'product_brief' => 'Iklan fashion jas blazer pria/wanita, kemeja linen, dan sepatu kulit elegan.',
                'stage_bg' => '#0B0908',
                'accent_color' => '#EAB308',
                'text_color' => '#FAF7F2',
                'logo_asset_uuid' => null,
                'duration_sec' => 20,
                'bpm' => 90,
                'music_mood' => 'fashion_piano',
                'sfx_enabled' => true,
                'motion_blur' => false,
                'beats' => [
                    self::makeBeat('S1', 0.0, 2.4, 'logo_intro', 'ATELIER NUSANTARA', 'Tailored Collection', '', '', 'Garis emas menjadi logo', 50, 50, 1.0, 'whoosh', 'circle_logo', 'Dark warm editorial fashion backdrop with subtle golden spotlight'),
                    self::makeBeat('S2', 2.4, 5.2, 'product_hero', 'Siluet Tegas & Modern.', 'Jas Slim-Fit Wol Premium.', 'Rp 790rb', 'Rp 1,2jt', 'Tampilkan jas utama', 50, 45, 1.1, 'bass_drop', 'spotlight_ring', 'Tailored charcoal luxury mens blazer on dark minimal mannequin with warm golden rim lighting, editorial fashion photography'),
                    self::makeBeat('S3', 5.2, 8.2, 'detail_callout', 'Kerah & Jahitan Halus.', 'Dikerjakan penjahit berpengalaman.', '', '', 'Zoom kerah & kancing', 48, 34, 1.7, 'tap', 'pointer', 'Macro detail of tailored wool suit lapel stitching and matte horn button in warm studio lighting'),
                    self::makeBeat('S4', 8.2, 11.2, 'detail_callout', 'Kain Adem & Jatuh.', 'Lapisan furing lembut anti kusut.', '', '', 'Zoom tekstur kain', 55, 60, 1.65, 'tap', 'pointer', 'Close-up draped luxury wool suiting fabric texture with soft directional golden lighting'),
                    self::makeBeat('S5', 11.2, 14.4, 'multi_product_showcase', 'Padukan Tampilanmu.', 'Jas · Kemeja · Sepatu Pantofel', 'Paket Lengkap Rp 1,3jt', '', 'Trio outfit combo', 50, 50, 1.05, 'whoosh', 'draw_route', 'Flatlay luxury menswear ensemble with blazer, crisp white shirt, and polished leather derby shoes on dark slate'),
                    self::makeBeat('S6', 14.4, 17.4, 'testimonial_badge', 'Garansi Tukar Ukuran.', 'Gratis ongkir seluruh Indonesia.', '', '', 'Notifikasi garansi & rating', 50, 50, 1.0, 'chime', 'spotlight_ring', 'Confident young Indonesian executive wearing tailored blazer in warm modern lobby, shallow depth of field'),
                    self::makeBeat('S7', 17.4, 20.0, 'tagline_endcard', 'Potongan Rapi, Percaya Diri.', 'Kunjungi katalog resmi kami.', 'Free Alterasi', '', 'End card + CTA', 50, 50, 1.0, 'whoosh', 'underline', 'Minimalist dark fashion runway light beam backdrop'),
                ],
            ],
            'food' => [
                'category' => 'food',
                'brand_name' => 'KOPI & ROTI SENJA',
                'tagline' => 'Hangat Setiap Tegukan.',
                'cta_text' => 'Pesan Antar atau Ambil di Outlet',
                'product_brief' => 'Iklan kuliner makanan dan minuman segar: kopi gula aren + croissant mentega hangat.',
                'stage_bg' => '#120A06',
                'accent_color' => '#F97316',
                'text_color' => '#FFF7ED',
                'logo_asset_uuid' => null,
                'duration_sec' => 18,
                'bpm' => 112,
                'music_mood' => 'food_groove',
                'sfx_enabled' => true,
                'motion_blur' => false,
                'beats' => [
                    self::makeBeat('S1', 0.0, 2.0, 'logo_intro', 'KOPI & ROTI SENJA', 'Fresh Daily Crafted', '', '', 'Logo intro hangat', 50, 50, 1.0, 'whoosh', 'circle_logo', 'Warm dark coffee shop mood background with golden bokeh lights'),
                    self::makeBeat('S2', 2.0, 4.8, 'product_hero', 'Es Kopi Gula Aren.', '100% Arabika & susu segar pilihan.', 'Rp 18rb', 'Rp 26rb', 'Hero minuman utama', 50, 50, 1.15, 'bass_drop', 'spotlight_ring', 'Iced palm sugar latte in crystal clear glass with caramel swirl and condensation droplets on dark rustic table, commercial food photography'),
                    self::makeBeat('S3', 4.8, 7.6, 'detail_callout', 'Renyah di Luar.', 'Croissant butter panggang tiap pagi.', '', '', 'Zoom tekstur croissant', 52, 48, 1.65, 'tap', 'pointer', 'Golden flaky artisan butter croissant broken open showing airy honeycomb layers and warm steam, macro food shot'),
                    self::makeBeat('S4', 7.6, 11.0, 'multi_product_showcase', 'Paket Hemat Pagi!', '1 Kopi Aren + 1 Croissant Hangat', 'Cuma Rp 32rb', 'Rp 48rb', 'Tampilan paket combo', 50, 50, 1.05, 'type', 'draw_route', 'Iced coffee glass beside golden croissant on dark wooden cafe tray with warm morning sunlight'),
                    self::makeBeat('S5', 11.0, 14.2, 'testimonial_badge', '100% Bahan Segar & Halal.', 'Siap antar hangat dalam 20 menit.', '', '', 'Rating pelanggan 4.9', 50, 50, 1.0, 'chime', 'spotlight_ring', 'Barista pouring fresh espresso crema into glass in cozy artisan cafe'),
                    self::makeBeat('S6', 14.2, 18.0, 'tagline_endcard', 'Hangat Setiap Tegukan.', 'Tersedia di GoFood, GrabFood & Outlet.', 'Promo Hari Ini', '', 'End card kuliner', 50, 50, 1.0, 'whoosh', 'underline', 'Warm dark cafe bokeh ambiance backdrop'),
                ],
            ],
            'app' => [
                'category' => 'app',
                'brand_name' => 'KILAT RIDE',
                'tagline' => 'Pasti Sampai Tujuan.',
                'cta_text' => 'Download Gratis di App Store & Play Store',
                'product_brief' => 'Iklan aplikasi ojek & pesan antar ala spec ad PDF dengan mockup layar HP, ketuk ikon, rute peta, dan notif sampai.',
                'stage_bg' => '#050A06',
                'accent_color' => '#00AA13',
                'text_color' => '#F8FAFC',
                'logo_asset_uuid' => null,
                'duration_sec' => 20,
                'bpm' => 96,
                'music_mood' => 'tech_pluck',
                'sfx_enabled' => true,
                'motion_blur' => false,
                'beats' => [
                    self::makeBeat('S1', 0.0, 2.2, 'logo_intro', 'KILAT RIDE', 'Ojek & Antar Cepat', '', '', 'Titik hijau melingkar jadi logo', 50, 50, 1.0, 'whoosh', 'circle_logo', 'Deep obsidian black stage with soft emerald green ambient glow'),
                    self::makeBeat('S2', 2.2, 4.2, 'app_phone_mockup', 'Beranda Aplikasi.', 'Ketuk layanan ojek cepat.', '', '', 'Ketuk ikon layanan', 38, 42, 1.25, 'tap', 'spotlight_ring', 'Clean modern mobile ride-hailing app home screen UI with emerald green service icons on white card'),
                    self::makeBeat('S3', 4.2, 6.8, 'app_phone_mockup', 'Mau ke mana?', 'Ketik tujuan, pilih saran teratas.', '', '', 'Ketik Stasiun & pilih', 52, 26, 1.4, 'type', 'pointer', 'Mobile app destination search screen showing typed Station result suggestion list in clean green accent UI'),
                    self::makeBeat('S4', 6.8, 9.6, 'app_phone_mockup', 'Rute muncul.', 'Tarif transparan langsung tampil.', 'Rp 11.500', '', 'Garis rute tergambar', 50, 55, 1.35, 'whoosh', 'draw_route', 'Mobile navigation map screen with glowing green route line between pickup and station destination plus price bottom sheet'),
                    self::makeBeat('S5', 9.6, 12.4, 'app_phone_mockup', 'Driver ketemu.', 'Ketuk Book, langsung meluncur.', '', '', 'Ketuk tombol Book', 50, 84, 1.3, 'radar', 'spotlight_ring', 'Ride booking confirmation screen showing driver radar match and green Book button'),
                    self::makeBeat('S6', 12.4, 15.2, 'product_hero', 'Dijemput 2 menit.', 'Pantau posisi driver real-time.', '', '', 'Kota malam isometrik', 50, 50, 1.15, 'bass_drop', 'draw_route', 'Dark isometric night city map with glowing green route line and scooter rider heading toward pickup pin'),
                    self::makeBeat('S7', 15.2, 17.6, 'testimonial_badge', 'Kamu sudah sampai!', 'Perjalanan aman · Rating Bintang 5.', '', '', 'Notifikasi sampai + bintang 5', 50, 50, 1.0, 'chime', 'spotlight_ring', 'Arrived at train station entrance at dusk with sleek scooter parked cleanly'),
                    self::makeBeat('S8', 17.6, 20.0, 'tagline_endcard', 'Pasti Sampai Tujuan.', 'Mau ke mana, ada yang jemput.', 'Gratis Ongkir Perdana', '', 'End card + tagline', 50, 50, 1.0, 'whoosh', 'underline', 'Dark emerald atmospheric gradient backdrop with subtle light dust'),
                ],
            ],
            'catalog' => [
                'category' => 'catalog',
                'brand_name' => 'TOKO SERBA ADA',
                'tagline' => 'Lengkap, Hemat, Terpercaya.',
                'cta_text' => 'Checkout Paket Bundle Sekarang',
                'product_brief' => 'Iklan katalog multi-produk menampilkan beberapa item sekaligus dalam 1 paket promo.',
                'stage_bg' => '#060D16',
                'accent_color' => '#38BDF8',
                'text_color' => '#F8FAFC',
                'logo_asset_uuid' => null,
                'duration_sec' => 20,
                'bpm' => 108,
                'music_mood' => 'food_groove',
                'sfx_enabled' => true,
                'motion_blur' => false,
                'beats' => [
                    self::makeBeat('S1', 0.0, 2.2, 'logo_intro', 'TOKO SERBA ADA', 'Promo Katalog Spesial', '', '', 'Logo intro neon biru', 50, 50, 1.0, 'whoosh', 'circle_logo', 'Deep navy dark stage with cyan studio rim light'),
                    self::makeBeat('S2', 2.2, 5.2, 'product_hero', 'Produk #1 Terlaris.', 'Kualitas teruji, garansi resmi.', 'Rp 99rb', 'Rp 149rb', 'Tampil produk ke-1', 50, 50, 1.12, 'bass_drop', 'spotlight_ring', 'Clean modern lifestyle gadget product centered on dark studio pedestal with cyan glow'),
                    self::makeBeat('S3', 5.2, 8.2, 'product_hero', 'Produk #2 Favorit.', 'Desain ringkas mudah dibawa.', 'Rp 129rb', 'Rp 189rb', 'Tampil produk ke-2', 50, 50, 1.12, 'whoosh', 'spotlight_ring', 'Minimalist everyday carry backpack on dark studio backdrop with soft cyan key light'),
                    self::makeBeat('S4', 8.2, 11.2, 'detail_callout', 'Material Tahan Air.', 'Awet untuk pemakaian harian.', '', '', 'Zoom fitur unggulan', 50, 45, 1.65, 'tap', 'pointer', 'Water droplets beading off durable waterproof technical fabric macro photography'),
                    self::makeBeat('S5', 11.2, 14.8, 'multi_product_showcase', 'Beli Paket Lebih Hemat!', 'Gabung semua item jadi 1 harga.', 'Paket Rp 199rb', 'Rp 338rb', 'Grid katalog multi-produk', 50, 50, 1.05, 'type', 'draw_route', 'Collection of matching everyday lifestyle accessories arranged neatly on dark slate table'),
                    self::makeBeat('S6', 14.8, 17.6, 'testimonial_badge', 'Bisa COD & Gratis Ongkir!', 'Dikirim di hari yang sama.', '', '', 'Notifikasi jaminan kirim', 50, 50, 1.0, 'chime', 'spotlight_ring', 'Clean neatly packed shipping parcel ready for express courier pickup'),
                    self::makeBeat('S7', 17.6, 20.0, 'tagline_endcard', 'Lengkap, Hemat, Terpercaya.', 'Klik link di bio atau keranjang.', 'Hemat 40%', '', 'End card promo', 50, 50, 1.0, 'whoosh', 'underline', 'Deep navy stage with cyan spotlight lines'),
                ],
            ],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rawBeats
     * @return list<array<string, mixed>>
     */
    public static function normalizeBeats(array $rawBeats): array
    {
        $clean = [];
        foreach (array_values($rawBeats) as $idx => $b) {
            if (! is_array($b)) {
                continue;
            }
            $start = round(max(0.0, (float) ($b['start_sec'] ?? ($idx * 2.5))), 2);
            $end = round(max($start + 0.5, (float) ($b['end_sec'] ?? ($start + 2.5))), 2);
            $layout = in_array((string) ($b['layout'] ?? ''), self::LAYOUTS, true)
                ? (string) $b['layout']
                : 'product_hero';
            $sfx = in_array((string) ($b['sfx'] ?? ''), self::SFX_KINDS, true)
                ? (string) $b['sfx']
                : 'whoosh';
            $lineMode = in_array((string) ($b['accent_line_mode'] ?? ''), self::LINE_MODES, true)
                ? (string) $b['accent_line_mode']
                : 'spotlight_ring';

            $secondary = [];
            if (is_array($b['secondary_media_uuids'] ?? null)) {
                $secondary = array_values(array_filter(array_map('strval', $b['secondary_media_uuids'])));
            }

            $clean[] = [
                'id' => trim((string) ($b['id'] ?? '')) ?: ('S'.($idx + 1)),
                'start_sec' => $start,
                'end_sec' => $end,
                'layout' => $layout,
                'callout_title' => Str::limit(trim((string) ($b['callout_title'] ?? '')), 80, ''),
                'callout_subtitle' => Str::limit(trim((string) ($b['callout_subtitle'] ?? '')), 140, ''),
                'price_badge' => Str::limit(trim((string) ($b['price_badge'] ?? '')), 40, ''),
                'old_price' => Str::limit(trim((string) ($b['old_price'] ?? '')), 40, ''),
                'action_label' => Str::limit(trim((string) ($b['action_label'] ?? '')), 80, ''),
                'tap_x' => max(5, min(95, (int) ($b['tap_x'] ?? 50))),
                'tap_y' => max(5, min(95, (int) ($b['tap_y'] ?? 50))),
                'zoom_scale' => round(max(1.0, min(2.4, (float) ($b['zoom_scale'] ?? 1.15))), 2),
                'sfx' => $sfx,
                'accent_line_mode' => $lineMode,
                'image_prompt' => Str::limit(trim((string) ($b['image_prompt'] ?? '')), 350, ''),
                'media_asset_uuid' => ! empty($b['media_asset_uuid']) ? (string) $b['media_asset_uuid'] : null,
                'media_is_video' => (bool) ($b['media_is_video'] ?? false),
                'secondary_media_uuids' => array_slice($secondary, 0, 4),
            ];
        }

        return $clean;
    }

    /**
     * Generate a precision per-second Beat Sheet with Gemini AI tailored to any product category.
     *
     * @param  array<string, mixed>  $params
     * @return array{brand_name: string, tagline: string, cta_text: string, stage_bg: string, accent_color: string, bpm: int, music_mood: string, beats: list<array<string, mixed>>}
     */
    public function generateBeatSheetWithGemini(User $user, array $params): array
    {
        if ($this->keyPool->acquire($user, ApiKeyProvider::Gemini) === null) {
            throw new ProviderKeyException(
                'Silakan pasang minimal 1 API key Google Gemini terlebih dahulu.',
                'NO_VALID_KEY',
                retryable: false,
            );
        }

        $category = (string) ($params['category'] ?? 'unboxing');
        $brandName = trim((string) ($params['brand_name'] ?? 'BRAND KITA'));
        $tagline = trim((string) ($params['tagline'] ?? ''));
        $cta = trim((string) ($params['cta_text'] ?? 'Order Sekarang'));
        $brief = trim((string) ($params['product_brief'] ?? 'Promosi produk unggulan'));
        $durationSec = max(10, min(45, (int) ($params['duration_sec'] ?? 20)));
        $language = (string) ($params['language_code'] ?? 'id');
        $attachedNote = trim((string) ($params['attached_media_note'] ?? ''));

        $system = 'Anda adalah Creative Motion Ad Director profesional (gaya iklan spec-ad berpresisi per detik seperti studio Remotion). '
            .'Buat skenario iklan yang fokus pada SATU cerita utuh tanpa campur aduk layanan, dengan transisi waktu per detik yang presisi dari 0.0 hingga durasi total, '
            .'callout teks singkat yang sangat terbaca di layar HP/monitor, serta prompt gambar komersial studio dalam bahasa Inggris untuk tiap adegan.';

        $userPrompt = implode("\n", array_filter([
            "Kategori Iklan: {$category}",
            "Nama Brand: {$brandName}",
            $tagline !== '' ? "Tagline: {$tagline}" : null,
            "CTA: {$cta}",
            "Brief Produk / Jasa: {$brief}",
            "Durasi Total Video: {$durationSec} detik (buat 6 sampai 9 adegan S1..S9 yang menyambung rapat dari 0.0 sampai {$durationSec}.0).",
            'Bahasa Teks Layar: '.($language === 'en' ? 'English' : 'Bahasa Indonesia singkat & punchy (maks 4-6 kata untuk callout_title)'),
            $attachedNote !== '' ? "Bahan foto/screenshot yang sudah dilampirkan user: {$attachedNote}" : null,
            'Pilihan layout valid: logo_intro, app_phone_mockup, product_hero, detail_callout, unboxing_reveal, multi_product_showcase, testimonial_badge, tagline_endcard.',
            'Aturan penting: Adegan pertama (S1) pakai logo_intro; adegan terakhir pakai tagline_endcard. Pastikan accent_line_mode (circle_logo, draw_route, spotlight_ring, pointer, underline) mengalir nyambung.',
            'Pilihan sfx valid: none, tap, type, whoosh, radar, chime, bass_drop.',
            'Untuk music_mood pilih salah satu: tech_pluck, fashion_piano, food_groove, unboxing_pulse.',
        ]));

        $schema = [
            'type' => 'object',
            'required' => ['brand_name', 'tagline', 'cta_text', 'stage_bg', 'accent_color', 'bpm', 'music_mood', 'beats'],
            'properties' => [
                'brand_name' => ['type' => 'string'],
                'tagline' => ['type' => 'string'],
                'cta_text' => ['type' => 'string'],
                'stage_bg' => ['type' => 'string'],
                'accent_color' => ['type' => 'string'],
                'bpm' => ['type' => 'integer'],
                'music_mood' => ['type' => 'string'],
                'beats' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'required' => ['id', 'start_sec', 'end_sec', 'layout', 'callout_title', 'callout_subtitle', 'sfx', 'accent_line_mode', 'image_prompt'],
                        'properties' => [
                            'id' => ['type' => 'string'],
                            'start_sec' => ['type' => 'number'],
                            'end_sec' => ['type' => 'number'],
                            'layout' => ['type' => 'string'],
                            'callout_title' => ['type' => 'string'],
                            'callout_subtitle' => ['type' => 'string'],
                            'price_badge' => ['type' => 'string'],
                            'old_price' => ['type' => 'string'],
                            'action_label' => ['type' => 'string'],
                            'tap_x' => ['type' => 'integer'],
                            'tap_y' => ['type' => 'integer'],
                            'zoom_scale' => ['type' => 'number'],
                            'sfx' => ['type' => 'string'],
                            'accent_line_mode' => ['type' => 'string'],
                            'image_prompt' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
        ];

        $result = $this->keyPool->runWithRotation(
            $user,
            ApiKeyProvider::Gemini,
            fn (UserApiKey $key): array => $this->textProvider->generateJson($system, $userPrompt, $schema, $key),
        );

        return [
            'brand_name' => Str::limit(trim((string) ($result['brand_name'] ?? $brandName)), 60, '') ?: $brandName,
            'tagline' => Str::limit(trim((string) ($result['tagline'] ?? $tagline)), 100, ''),
            'cta_text' => Str::limit(trim((string) ($result['cta_text'] ?? $cta)), 80, ''),
            'stage_bg' => preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($result['stage_bg'] ?? '')) ? (string) $result['stage_bg'] : '#08070F',
            'accent_color' => preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($result['accent_color'] ?? '')) ? (string) $result['accent_color'] : '#F59E0B',
            'bpm' => max(75, min(135, (int) ($result['bpm'] ?? 96))),
            'music_mood' => in_array((string) ($result['music_mood'] ?? ''), ['tech_pluck', 'fashion_piano', 'food_groove', 'unboxing_pulse'], true)
                ? (string) $result['music_mood']
                : 'unboxing_pulse',
            'beats' => self::normalizeBeats(is_array($result['beats'] ?? null) ? $result['beats'] : []),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function makeBeat(
        string $id,
        float $start,
        float $end,
        string $layout,
        string $title,
        string $subtitle,
        string $price,
        string $oldPrice,
        string $actionLabel,
        int $tapX,
        int $tapY,
        float $zoom,
        string $sfx,
        string $lineMode,
        string $imagePrompt,
    ): array {
        return [
            'id' => $id,
            'start_sec' => $start,
            'end_sec' => $end,
            'layout' => $layout,
            'callout_title' => $title,
            'callout_subtitle' => $subtitle,
            'price_badge' => $price,
            'old_price' => $oldPrice,
            'action_label' => $actionLabel,
            'tap_x' => $tapX,
            'tap_y' => $tapY,
            'zoom_scale' => $zoom,
            'sfx' => $sfx,
            'accent_line_mode' => $lineMode,
            'image_prompt' => $imagePrompt,
            'media_asset_uuid' => null,
            'media_is_video' => false,
            'secondary_media_uuids' => [],
        ];
    }
}
