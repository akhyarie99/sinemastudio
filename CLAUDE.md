# CLAUDE.md — Sinema Studio

> Panduan kerja untuk Claude Code. **Sumber kebenaran fitur = `PRD.md`** (di root repo). Jika ada konflik, PRD menang; jika PRD ambigu, tulis asumsi di `docs/DECISIONS.md` lalu lanjut.

## 1. Ringkasan Proyek
SaaS studio video YouTube sinematik berbasis AI: ide → 3 angle → naskah per adegan (N adegan × 4 shot) → gambar + voice over → penggabungan & render MP4 **di browser**. Plus tab **Konten Motion** (animasi 2D ≤ 3 menit).

- Stack: **Laravel 12, PHP 8.3, Vue 3 (`<script setup>`), Inertia.js, Pinia, Tailwind, PostgreSQL 16, Redis 7, Horizon**.
- Bahasa UI & komentar user-facing: **Bahasa Indonesia**. Kode, nama variabel, commit message: **Inggris**.
- Zona waktu aplikasi: `Asia/Jakarta` (kuota render harian reset 00:00 WIB). Simpan waktu DB dalam UTC.

## 2. Perintah Wajib
```bash
# Setup awal
composer create-project laravel/laravel sinema-studio && cd sinema-studio
composer require inertiajs/inertia-laravel laravel/socialite laravel/horizon laravel/pennant \
  league/flysystem-aws-s3-v3 intervention/image midtrans/midtrans-php opis/json-schema
composer require --dev pestphp/pest pestphp/pest-plugin-laravel larastan/larastan laravel/pint
php artisan inertia:middleware && php artisan horizon:install && php artisan pennant:install
npm i vue @inertiajs/vue3 pinia @vueuse/core vue-i18n tailwindcss mp4-muxer ajv gsap
npm i -D vite @vitejs/plugin-vue typescript vitest @playwright/test

# Harian
php artisan serve            # backend
npm run dev                  # Vite
php artisan horizon          # worker queue (WAJIB jalan saat menguji generate)
php artisan migrate:fresh --seed
./vendor/bin/pint            # format
./vendor/bin/phpstan analyse # level 6
./vendor/bin/pest            # tes backend
npm run test                 # vitest
npm run build                # pastikan lolos sebelum commit besar
```
**Sebelum menyatakan tugas selesai:** `pint` + `phpstan` + `pest` + `npm run test` + `npm run build` harus hijau. Jangan menonaktifkan tes untuk meloloskan build.

## 3. Struktur & Konvensi
```
app/Http/Controllers/*      # TIPIS: validasi (FormRequest) → panggil Service → return
app/Services/{Studio,Credits,Keys,Batch,Render,Motion,Seo}/   # logika bisnis
app/Providers/Ai/*          # adaptor provider (interface TextProvider/TtsProvider/ImageProvider/VideoProvider)
app/Jobs/*                  # satu job = satu operasi idempoten
app/Policies/*              # otorisasi per model
config/studio.php           # semua angka bisnis (kuota, biaya, limit) — JANGAN hardcode
database/seeders/*          # data katalog + DemoSeeder (hanya APP_ENV=local)
resources/js/render/*       # engine render browser (TS, tanpa dependensi Vue)
resources/js/render/motion/ # renderer Motion + schema.json
```
- PHP: `declare(strict_types=1);`, tipe return eksplisit, `final` untuk Service/Job, DTO untuk data lintas lapisan. PSR-12 via Pint.
- Vue: Composition API + `<script setup lang="ts">`, state global di Pinia, panggilan API lewat satu modul `resources/js/lib/api.ts`. Tidak ada logika bisnis di komponen.
- Nama tabel plural snake_case; model singular PascalCase; enum string via PHP backed enum.
- Semua string UI lewat `vue-i18n` (`resources/js/lang/id.json`, `en.json`). Dilarang menaruh teks Indonesia langsung di template (kecuali seeder/konten katalog).
- Migrasi harus reversibel (`down()` benar). Jangan edit migrasi yang sudah di-commit; buat migrasi baru.

## 4. Aturan Domain (JANGAN dilanggar)
### 4.1 Kredit
1. Semua perubahan saldo **hanya** lewat `CreditService` (mengunci baris user `FOR UPDATE`, menulis `credit_ledger` append-only, memperbarui `users.credit_balance` dalam **satu transaksi**).
2. Dilarang `UPDATE users SET credit_balance` di tempat lain. Dilarang `UPDATE/DELETE` pada `credit_ledger`.
3. Job berbayar: **potong dulu → proses → refund otomatis jika gagal/timeout** (`reason=refund`). Gunakan `idempotency_key` agar klik ganda tidak memotong dua kali.
4. Saldo tidak cukup → tolak **sebelum** memanggil provider; kembalikan `code: INSUFFICIENT_CREDITS`.
5. Command harian `credits:reconcile` harus menjamin `balance == SUM(ledger)`; ada tes untuknya.

### 4.2 API Key Pengguna
1. Disimpan terenkripsi (`Crypt::encryptString`), **tidak pernah** dikirim ke klien, **tidak pernah** masuk log. Tampilkan hanya `secret_hint` (contoh `AIza…XVwg`).
2. Maks 10 key per provider per user. Validasi dengan panggilan nyata sebelum disimpan. Tolak duplikat.
3. Rotasi: pilih key `valid` dengan `last_used_at` tertua; saat 429/quota → status `cooldown` + `cooldown_until`, coba key lain (maks 3 per job).
4. Pesan error ke pengguna harus ramah & berbahasa Indonesia; detail teknis hanya ke log admin (`generation_jobs.error_*`).

### 4.3 Generate & Antrean
- Semua panggilan AI berjalan di queue (`ai-text`, `ai-tts`, `ai-image`, `ai-video`), **tidak pernah** di request web.
- Batch generate: jeda antar item = `gap_seconds` (5/10/15/20). Item gagal **tidak menghentikan** batch; ringkasan akhir + tombol "Coba Ulang yang Gagal".
- Progres lewat SSE `/api/batches/{uuid}/stream`. Tab ditutup → job tetap lanjut.
- Output AI selalu JSON ber-schema; validasi dengan `opis/json-schema`; retry 1× bila rusak; jangan pernah `eval`/render HTML mentah dari AI.

### 4.4 Render & Kuota
- Render MP4 dilakukan **di browser**. Server hanya `POST /api/render/authorize` (hitung kuota) dan `POST /api/render/complete` (konfirmasi, token JWT 30 menit).
- 2× gratis/hari (reset 00:00 WIB); ke-3 dst = 14 kredit; nilai dari `config/studio.php`.
- Pratinjau dan render **memakai kode renderer yang sama** (fungsi murni `draw(ctx, t, scene)`).

### 4.5 Keamanan Wajib
- Semua kueri discope `user_id` + Policy. Tes akses lintas pengguna wajib ada.
- Upload: whitelist MIME, batas ukuran, nama file diacak, strip EXIF, simpan ke disk S3, akses lewat signed URL.
- Webhook Midtrans: verifikasi signature, idempoten per `gateway_ref`. Webhook duplikat tidak boleh menambah saldo dua kali.
- Jangan commit secret. `.env.example` harus lengkap tanpa nilai.

## 5. Penanganan Hak Cipta & Konten
- **Jangan** menyalin aset, copy, nama, atau gambar produk referensi mana pun. Semua ilustrasi Motion (SVG), ikon, FAQ, dan teks marketing dibuat sendiri.
- BGM bawaan harus berlisensi (CC0/komersial) — simpan info lisensi di `bgm_tracks.license`.
- Guardrail prompt per niche (Islami, Kesehatan, Berita, dll.) ada di `config/studio.php → niche_guardrails`; jangan dilonggarkan.

## 6. Pengujian
- **Pest Feature** untuk: auth, key (tambah/uji/rotasi/cooldown), kredit (potong/refund/idempotensi/rekonsiliasi), render authorize/complete, top-up + webhook, policy lintas user, validasi schema AI.
- Provider AI **selalu di-fake** pada tes (`Http::fake`, binding interface di container). Dilarang memanggil API sungguhan di CI.
- **Vitest** untuk: kompiler subtitle (pemecahan kalimat/waktu), timeline klip (durasi, loop/trim), validator scene JSON, auto-fix JSON.
- **Playwright** (smoke): login (mock Google) → input topik → angle (provider fake) → naskah → generate massal → render (video pendek).
- Skenario T-01 s.d. T-20 di `PRD.md §18` adalah **kriteria penerimaan**; buat tes yang memetakannya (beri nama `T01_...`).

## 7. Konfigurasi `.env.example` (wajib lengkap)
```
APP_NAME="Sinema Studio"
APP_TIMEZONE=Asia/Jakarta
DB_CONNECTION=pgsql
QUEUE_CONNECTION=redis
CACHE_STORE=redis
SESSION_DRIVER=redis
FILESYSTEM_DISK=s3
GOOGLE_CLIENT_ID=
GOOGLE_CLIENT_SECRET=
GOOGLE_REDIRECT_URI=
MIDTRANS_SERVER_KEY=
MIDTRANS_CLIENT_KEY=
MIDTRANS_IS_PRODUCTION=false
KIE_API_KEY=
KIE_BASE_URL=
STUDIO_SIGNUP_CREDITS=4
STUDIO_FREE_RENDERS_PER_DAY=2
STUDIO_EXTRA_RENDER_COST=14
STUDIO_IMAGE_PRO_COST=1
STUDIO_MAX_KEYS_PER_PROVIDER=10
STUDIO_DEFAULT_GAP_SECONDS=10
```

## 8. Rencana Kerja Fase 1 (kerjakan berurutan, commit per butir)
Tujuan: **Login → pasang key valid → saldo tampil**; tes unit ledger & rotasi key hijau.

1. `chore: scaffold` — install paket §2, Pint/PHPStan/Pest, CI GitHub Actions (pint, phpstan, pest, vitest, build).
2. `feat(db): core tables` — migrasi `users`, `user_api_keys`, `user_preferences`, `credit_ledger`, `site_settings` sesuai `PRD §7.1, §7.5`.
3. `feat(db): catalog tables + seeders` — migrasi katalog `PRD §7.2`; seeder `NicheSeeder`, `MotionStyleSeeder`, `VisualStyleSeeder`, `VoiceSeeder`, `SubtitleStyleSeeder`, `CameraEffectSeeder`, `OverlayEffectSeeder`, `ColorFilterSeeder`, `LanguageSeeder`, `AiModelSeeder`, `CreditPackageSeeder`, `FaqSeeder` (isi `PRD §13`). Data demo realistis Indonesia di `DemoSeeder` (hanya local).
4. `feat(auth): google oauth` — Socialite, buat user + saldo `STUDIO_SIGNUP_CREDITS` + ledger `signup`; middleware `banned`; sesi maks 5 perangkat.
5. `feat(credits): ledger service` — `CreditService` (charge/refund/adjust), tes konkurensi (dua request bersamaan tidak boleh membuat saldo negatif), command `credits:reconcile`.
6. `feat(keys): api key manager` — CRUD + uji koneksi Gemini & Cloudflare (provider fake di tes), enkripsi, hint, batas 10, rotasi + cooldown (`KeyPool` service).
7. `feat(ui): shell` — layout Inertia, header (Tutorial, Info Update, Install App, Saldo + Top Up, Proyek Saya, APIKey Google n/10, APIKey Cloudflare n/10), modal key (panduan 5 langkah, tes, simpan, daftar slot), modal pengumuman, tombol live support, i18n id/en.
8. `feat(pwa): manifest + service worker` — cache shell, tombol Install App (`beforeinstallprompt` + petunjuk iOS).
9. `test: acceptance T-01..T-04, T-18, T-19` — lihat `PRD §18`.
10. `docs: README` — cara setup lokal, `.env`, menjalankan Horizon, menjalankan tes.

**Definition of Done tiap butir:** kode + tes + i18n + error/empty state + migrasi reversibel + README/CHANGELOG diperbarui + `pint/phpstan/pest/vitest/build` hijau.

## 9. Hal yang Dilarang
- Memanggil provider AI dari controller/request web atau dari browser.
- Menyimpan API key pengguna plaintext atau mengirimnya ke frontend.
- Mengubah saldo kredit di luar `CreditService`.
- Menaruh angka bisnis (biaya, kuota, limit) di kode; semuanya di `config/studio.php` / `site_settings`.
- Menyalin teks/aset/nama dari produk referensi.
- Menambah dependensi besar tanpa mencatat alasan di `docs/DECISIONS.md`.
- Melewati tes atau menurunkan level PHPStan agar lolos.

## 10. Asumsi yang Harus Diverifikasi Saat Menyentuh Area Terkait
Tandai `// TODO(verify):` dan catat di `docs/DECISIONS.md`:
- Nama model Gemini (teks & TTS), nama suara prebuilt, dan **gender tiap suara** (`VoiceSeeder`).
- Endpoint/parameter Cloudflare Workers AI (model gambar) dan Kie.ai (Z-Image, video).
- Harga kredit Image-to-Video terhadap biaya provider aktual (margin ≥ 30%).
- Dukungan WebCodecs di perangkat target (fallback ffmpeg.wasm).
- Pertanyaan terbuka di `PRD §20` (terutama garansi render vs kuota harian).
