# Architectural & Implementation Decisions — Sinema Studio

## 1. Local Windows Development vs Production Target
- **PHP version:** Production & CI target PHP 8.3 (with `ext-pcntl`, `ext-posix`, `pdo_pgsql`, `redis`). Local Windows XAMPP runs PHP 8.2.12 without `ext-pcntl`/`ext-posix`, so `composer.json` allows `^8.2` and `laravel/horizon` is installed with `--ignore-platform-req=ext-pcntl --ignore-platform-req=ext-posix` on Windows.
- **Database & Queue in Testing:** `phpunit.xml` uses SQLite `:memory:` and `sync` queue / `array` cache & session so CI and local tests run rapidly without external services. Migrations avoid raw PostgreSQL-only DDL unless wrapped in driver checks so both PostgreSQL 16 and SQLite execute cleanly.

## 2. Timezone Handling
- `config/app.php` keeps `timezone => 'UTC'` so all DB timestamps (`created_at`, `updated_at`, `cooldown_until`, etc.) are persisted in UTC.
- Business rules tied to Indonesian midnight (daily free render quota reset at `00:00 WIB`) explicitly use `config('studio.timezone')` (`Asia/Jakarta`).

## 3. Open Assumptions (`// TODO(verify):`)
- **Gemini models & TTS voices:** Default model names (`gemini-2.5-flash` for text, `gemini-2.5-flash-preview-tts` for TTS) and prebuilt voice genders in `VoiceSeeder` are seeded per `PRD.md §13.4` and marked for verification against live Gemini docs before production release.
- **Cloudflare Workers AI:** REST endpoint `@cf/black-forest-labs/flux-1-schnell` with optional custom worker URL fallback.
- **Render Guarantee (`BR-05`):** Modeled as complementary project-level unlimited render pass once purchased (14 credits), checked after daily free quota or alongside it per `PRD §8` rule.
