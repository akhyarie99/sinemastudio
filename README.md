# Sinema Studio

Platform SaaS studio produksi video YouTube sinematik dan Konten Motion berbasis AI dengan render MP4 langsung di browser.

> Dokumentasi spesifikasi fitur berada di [PRD.md](PRD.md) dan panduan pengembangan di [CLAUDE.md](CLAUDE.md).

## Prasyarat

- **PHP 8.2+** (direkomendasikan **PHP 8.3** dengan ekstensi `pdo_pgsql`, `gd`, `mbstring`, `xml`, `bcmath`, `openssl`, `curl`; di Linux/WSL aktifkan `pcntl` dan `posix` untuk Laravel Horizon)
- **Composer 2.x**
- **Node.js 22+** & **npm**
- **PostgreSQL 16** & **Redis 7** (untuk produksi/staging; pengembangan lokal dapat memakai SQLite + database queue/session)

## Setup Lokal

1. **Instal dependensi backend & frontend**
   ```bash
   # Linux / macOS / WSL
   composer install
   npm install

   # Windows (jika PHP lokal belum memiliki ext-pcntl / ext-posix untuk Horizon)
   composer install --ignore-platform-req=ext-pcntl --ignore-platform-req=ext-posix
   npm install
   ```

2. **Siapkan environment `.env`**
   ```bash
   cp .env.example .env
   php artisan key:generate
   ```
   Isi kredensial pada `.env`:
   - `DB_*`: koneksi PostgreSQL 16 (atau `DB_CONNECTION=sqlite` untuk pengembangan cepat tanpa server PostgreSQL).
   - `REDIS_*`, `QUEUE_CONNECTION=redis`, `CACHE_STORE=redis`, `SESSION_DRIVER=redis`.
   - `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GOOGLE_REDIRECT_URI` (OAuth Google).
   - `FILESYSTEM_DISK=s3` + `AWS_*` (R2 / MinIO / S3).
   - `MIDTRANS_SERVER_KEY`, `MIDTRANS_CLIENT_KEY`, `MIDTRANS_IS_PRODUCTION`.
   - `KIE_API_KEY`, `KIE_BASE_URL`.
   - Nilai bisnis (`STUDIO_SIGNUP_CREDITS=4`, `STUDIO_FREE_RENDERS_PER_DAY=2`, `STUDIO_EXTRA_RENDER_COST=14`, `STUDIO_IMAGE_PRO_COST=1`, `STUDIO_MAX_KEYS_PER_PROVIDER=10`, `STUDIO_DEFAULT_GAP_SECONDS=10`).

3. **Migrasi & Seeding Database**
   ```bash
   php artisan migrate:fresh --seed
   ```
   > `DemoSeeder` otomatis hanya berjalan saat `APP_ENV=local`.

4. **Menjalankan Aplikasi**
   ```bash
   # Terminal 1: Backend Laravel
   php artisan serve

   # Terminal 2: Frontend Vite
   npm run dev

   # Terminal 3: Worker Queue Horizon (Linux / macOS / WSL)
   php artisan horizon
   # Alternatif sementara di Windows lokal tanpa pcntl:
   php artisan queue:work
   ```

## Perintah Pemeriksaan & Pengujian

Sebelum commit atau rilis, pastikan seluruh pemeriksaan berikut lolos:

```bash
./vendor/bin/pint --test
./vendor/bin/phpstan analyse --memory-limit=512M
./vendor/bin/pest
npm run typecheck
npm run test
npm run build
```

## Perintah Operasional Penting

- **Rekonsiliasi saldo kredit harian** (dijadwalkan pukul 00:05 WIB):
  ```bash
  php artisan credits:reconcile
  ```
- **Pemantauan saldo Kie.ai** (dijadwalkan tiap 15 menit, otomatis menonaktifkan `pro-generation` jika di bawah ambang):
  ```bash
  php artisan provider:balance
  ```
- **Pembersihan proyek di tempat sampah (> 30 hari)** (dijadwalkan pukul 02:00 WIB):
  ```bash
  php artisan projects:purge-deleted
  ```
- **Smoke Test E2E (Playwright)** (saat server lokal aktif):
  ```bash
  npm run test:e2e
  ```

## Status Fase Implementasi

- **Fase 1 (Fondasi):** Selesai — Scaffold Laravel 12 + Vue 3 + Inertia, migrasi & seeder katalog, Google OAuth + batas 5 perangkat + middleware `banned`, `CreditService` (ledger append-only + `credits:reconcile`), manajer API key terenkripsi + rotasi `KeyPool`, UI shell + modal + i18n `id`/`en`, PWA manifest + service worker.
- **Fase 2 (Motion MVP):** Selesai — Migrasi `projects`, `assets`, `motion_plans`, `generation_jobs`, `render_usage`; `GeminiProvider` (Text JSON + TTS WAV); `MotionPlanSanitizer` + validator Ajv; renderer `stickman` & `flat`; engine browser WebCodecs + `mp4-muxer`; serta `Motion/Studio.vue`.
- **Fase 3 (Video AI Inti):** Selesai — Migrasi `scenes`, `shots`, `generation_batches`; `CloudflareImageProvider`; `ModerationService`, `CharacterDnaService`, `PromptTranslatorService`, `StudioScriptService` (16 adegan × 4 shot + SEO), `BatchService` + SSE stream; serta `Dashboard.vue` & `Project/Storyboard.vue`.
- **Fase 4 (Penggabungan & Monetisasi):** Selesai — `TopupService` + webhook Midtrans SHA512 idempoten; `RenderQuotaService` (2× gratis/hari reset 00:00 WIB, 14 kredit, Garansi Render, token 30 mnt); timeline compositor + kamera/partikel/filter/subtitle 15 gaya + BGM ducking; serta `Project/Merger.vue` & `TopupModal.vue`.
- **Fase 5 (Premium & Polishing):** Selesai — `KieImageProvider`, `KieVideoProvider`, `GenerateProImageJob`, `GenerateVideoJob`, `PollVideoJob` (potong di awal + refund otomatis + idempotensi); 5 renderer Motion sisanya; `Projects.vue` (duplikat, ekspor/impor JSON tersanitasi); serta `Admin/Index.vue`.
- **Fase 6 (Hardening & Uji Menyeluruh):** Selesai — `SecurityHeadersMiddleware`, halaman legal & privasi (`PrivacyController`), `DemoSeeder` lengkap proyek/order lokal, serta kriteria penerimaan `T-01..T-20`.
