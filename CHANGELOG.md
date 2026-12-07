# Changelog

All notable changes to Sinema Studio will be documented in this file.

## [Unreleased] - Fase 1 (Fondasi)
- `chore: scaffold` — Laravel 12 + Vue 3 + Inertia.js + Tailwind CSS + Pinia + Vue I18n + Pest + Larastan (level 6) + Pint + Vitest + GitHub Actions CI.
- `feat(db): core tables` — Migrasi dan model inti (`users`, `user_api_keys`, `user_preferences`, `credit_ledger`, `site_settings`) beserta enum & test.
- `feat(db): catalog tables + seeders` — Migrasi 14 tabel katalog (`PRD §7.2`) dan seluruh seeder (`NicheSeeder`, `MotionStyleSeeder`, `VisualStyleSeeder`, `VoiceSeeder`, `SubtitleStyleSeeder`, `CameraEffectSeeder`, `OverlayEffectSeeder`, `ColorFilterSeeder`, `BgmTrackSeeder`, `LanguageSeeder`, `AiModelSeeder`, `CreditPackageSeeder`, `FaqSeeder`, `AnnouncementSeeder`, `SiteSettingSeeder`, `DemoSeeder`).
- `feat(auth): google oauth` — Socialite Google OAuth, bonus pendaftaran `STUDIO_SIGNUP_CREDITS`, middleware `banned`, dan pembatasan maksimal 5 sesi perangkat aktif (`DeviceSessionService`).
- `feat(credits): ledger service` — `CreditService` (`charge`, `refund`, `adjust`, `reconcile`) dengan locking & idempotensi, command `credits:reconcile`, endpoint `GET /api/credits`, dan tes konkurensi.
- `feat(keys): api key manager` — CRUD & verifikasi koneksi Gemini/Cloudflare, enkripsi `Crypt`, masking `secret_hint`, batas 10 slot, policy per user, serta rotasi + cooldown otomatis (`KeyPool`).
- `feat(ui): shell` — Layout Inertia, header lengkap (`Tutorial`, `Info Update`, `Install App`, `Saldo + Top Up`, `Proyek Saya`, `APIKey Google n/10`, `APIKey Cloudflare n/10`), `KeyModal`, `AnnouncementModal`, `TopupModal`, `HelpTutorialModal`, `InstallGuideModal`, tombol melayang Live Support, Pinia stores, dan i18n `id`/`en`.
- `feat(pwa): manifest + service worker` — `manifest.webmanifest`, ikon aplikasi PNG/SVG, `sw.js` cache shell, halaman `offline.html`, dukungan `beforeinstallprompt` + panduan iOS Safari.
- `test: acceptance T-01..T-04, T-18, T-19` — Tes penerimaan Fase 1 sesuai `PRD §18`.
- `docs: README` — Panduan setup lokal, konfigurasi `.env`, Horizon, perintah uji, dan ringkasan status Fase 1.

## [Unreleased] - Fase 2 (Motion MVP)
- `feat(motion): studio + render engine` — Migrasi `projects`, `assets`, `motion_plans`, `generation_jobs`, `render_usage`; `GeminiProvider` (Text JSON + TTS WAV); `AssetService` (upload aman + signed URL); `MotionPlanSanitizer` + Ajv validator; renderer `stickman` & `flat`; engine WebCodecs + `mp4-muxer`; `RenderQuotaService`; serta `Motion/Studio.vue`.

## [Unreleased] - Fase 3 (Video AI Inti)
- `feat(video-ai): angles, staged script, dna, batch sse` — Migrasi `scenes`, `shots`, `generation_batches`; `CloudflareImageProvider` (crop rasio via GD); `ModerationService`, `CharacterDnaService` (idempoten), `PromptTranslatorService`, `StudioScriptService` (16 adegan × 4 shot + SEO), `BatchService` + SSE stream; serta UI Dashboard Video AI & `Project/Storyboard.vue`.

## [Unreleased] - Fase 4 (Penggabungan & Monetisasi)
- `feat(merger-monetization): merger studio + midtrans` — Migrasi `topup_orders`, `project_render_guarantee`; `TopupService` + webhook Midtrans SHA512 idempoten; `RenderQuotaService` (2× gratis/hari reset 00:00 WIB, 14 kredit, Garansi Render, token 30 mnt); timeline compositor + efek kamera/partikel/filter/subtitle 15 gaya + BGM ducking; `Project/Merger.vue` & `TopupModal.vue`.

## [Unreleased] - Fase 5 (Premium & Polishing)
- `feat(premium-admin): kie.ai, 5 motion renderers, projects, admin` — `KieImageProvider`, `KieVideoProvider`, `GenerateProImageJob`, `GenerateVideoJob`, `PollVideoJob` (potong di awal + refund otomatis + idempotensi); command `provider:balance` + Pennant `pro-generation`; 5 renderer Motion sisanya (`whiteboard`, `stickman_prehistoric`, `papercut`, `map`, `kinetic`); halaman `Projects.vue` (duplikat, ekspor/impor JSON tersanitasi, `projects:purge-deleted`); serta `Admin/Index.vue`.

## [Unreleased] - Fase 6 (Hardening & Uji Menyeluruh)
- `feat(hardening): security headers, privacy, demo seeder, T-01..T-20 & playwright` — `SecurityHeadersMiddleware`, `PrivacyController` (`/legal/terms`, `/legal/privacy`, `/api/account/export`, `/api/account`), `DemoSeeder` lengkap proyek & order lokal, suite penerimaan penuh `T-01..T-20`, serta `playwright.config.ts`.
