# PRD — Sinema Studio (nama kerja)

> Platform SaaS studio produksi video YouTube sinematik berbasis AI: dari ide → 3 angle cerita → naskah per adegan → storyboard visual → voice over → penggabungan & render MP4. Ditambah tab **Konten Motion** (video animasi 2D hingga 3 menit untuk Shorts/Reels/TikTok).

| Item | Nilai |
|---|---|
| Versi dokumen | 1.0 |
| Status | Siap eksekusi (Fase 1–4) |
| Stack | Laravel 12, Vue 3, Inertia.js, PostgreSQL, Redis, Laravel Horizon, Reverb/SSE |
| Bahasa UI | Bahasa Indonesia (i18n siap: id, en) |
| Penanda asumsi | **[ASUMSI]** = belum terverifikasi, harus dikonfirmasi saat implementasi |

---

## 0. Catatan Penting Sebelum Mulai

1. **Orisinalitas.** Dokumen ini mereplikasi *fitur dan alur kerja* produk referensi. Nama produk, logo, teks marketing, FAQ, ilustrasi contoh gaya visual, nomor rekening, dan video tutorial **harus dibuat sendiri**. Jangan menyalin aset visual atau copywriting mereka.
2. **Nama produk.** `Sinema Studio` hanya nama kerja. Ganti lewat `APP_NAME` di `.env` dan `resources/lang`.
3. **Model AI berubah cepat.** Nama model, endpoint, dan harga pada dokumen ini adalah default yang harus diverifikasi ke dokumentasi resmi penyedia saat implementasi. Semua dibuat konfigurabel (tabel `ai_models`, `config/studio.php`).
4. **Kepatuhan.** Pengguna bertanggung jawab atas konten yang dibuat. Sediakan Ketentuan Penggunaan, Kebijakan Privasi, dan filter konten terlarang (lihat §14).
5. **Backend vs browser.** Render MP4 dilakukan **di browser pengguna** (biaya server rendah). Server hanya menangani auth, data, antrean generate AI, kredit, dan penyimpanan aset.

---

## 1. Tujuan & Metrik Keberhasilan

### 1.1 Tujuan produk
- Memungkinkan kreator konten non-teknis membuat video YouTube 1–30 menit dan video pendek hingga 3 menit **tanpa software editing**.
- Menekan biaya pengguna: naskah, voice over, dan gambar standar **gratis** memakai API key milik pengguna (Gemini + Cloudflare Workers AI). Fitur premium memakai **kredit**.
- Menjaga **konsistensi karakter** antar adegan (Kunci Karakter / DNA).

### 1.2 Metrik (90 hari pasca-rilis)
| Metrik | Target |
|---|---|
| Waktu dari ide → naskah selesai | ≤ 90 detik (video 10 menit) |
| Keberhasilan generate massal 64 gambar + 16 VO tanpa intervensi | ≥ 90% |
| Keberhasilan render MP4 di browser (Android Chrome kelas menengah, video 10 menit) | ≥ 85% |
| Konversi pengguna terdaftar → top-up pertama | ≥ 8% |
| Waktu verifikasi top-up (otomatis) | ≤ 2 menit |

---

## 2. Ruang Lingkup

### 2.1 In scope
1. Autentikasi Google (OAuth) + profil + sesi multi-perangkat.
2. Dashboard dengan dua tab: **Konten Video AI** dan **Konten Motion**.
3. **Video AI:** pilih niche (16) → topik → bahasa → 3 angle → durasi → naskah N adegan × 4 shot → Kunci Karakter → pilih gaya visual (16) & suara (30) → generate massal gambar + VO → Image-to-Video opsional → Studio Penggabungan → render MP4.
4. **Motion:** 7 gaya visual → ide / naskah sendiri → durasi → naskah → suara → adegan (scene JSON) → pratinjau → render MP4 (browser).
5. Paket SEO YouTube otomatis (judul viral, deskripsi, hashtag, prompt thumbnail).
6. Manajemen API key (Gemini hingga 10 slot, Cloudflare hingga 10 slot) dengan rotasi otomatis & uji koneksi.
7. Kredit, top-up (Midtrans/Moota), riwayat transaksi, kuota render gratis harian.
8. Proyek tersimpan (Proyek Saya), simpan/muat ulang lengkap.
9. PWA (install app), Pusat Bantuan/FAQ, info update, live chat/CS WhatsApp.
10. Panel admin: pengguna, kredit manual, transaksi, katalog (niche/gaya/suara/model), pengumuman, log error provider.

### 2.2 Out of scope (v1)
- Kolaborasi multi-user dalam satu proyek.
- Editor timeline bebas (hanya urutan klip + efek preset).
- Aplikasi native iOS/Android (PWA saja).
- Upload otomatis ke YouTube.
- Voice cloning.

---

## 3. Persona & User Story

| Persona | Deskripsi |
|---|---|
| **Kreator Pemula (Rina, 27, Cilacap)** | Punya HP Android, belum pernah edit video, ingin channel sejarah/islami. |
| **Kreator Konsisten (Dedi, 34, Bandung)** | 3 channel, produksi 5 video/minggu, butuh batch & konsistensi karakter. |
| **Agensi Konten (Studio Nusantara Media)** | Produksi massal untuk klien, butuh banyak API key dan kredit besar. |
| **Admin Platform** | Verifikasi pembayaran, kelola katalog, moderasi. |

### User story utama
- US-01: Sebagai kreator, saya login dengan Google agar tidak perlu mengingat password.
- US-02: Saya memasukkan topik lalu mendapat 3 angle cerita lengkap dengan hook 10 detik agar bisa memilih yang paling menarik.
- US-03: Saya mendapat naskah per adegan dengan 4 prompt visual per adegan agar siap digenerate menjadi gambar.
- US-04: Saya mengunci karakter utama agar wajah dan pakaian konsisten di semua gambar.
- US-05: Saya menekan satu tombol untuk membuat semua gambar dan voice over berurutan, tanpa terkena limit API.
- US-06: Saya bisa mengganti/mengunggah gambar atau klip sendiri di setiap shot.
- US-07: Saya merender MP4 final di HP/laptop saya dengan subtitle, musik latar, dan efek kamera.
- US-08: Saya membuat video animasi pendek (stickman, whiteboard, dll.) dari satu ide.
- US-09: Saya top-up kredit lewat QRIS/VA dan saldo bertambah otomatis.
- US-10: Sebagai admin, saya bisa memberi kredit manual dan melihat error provider per pengguna.

---

## 4. Arsitektur Sistem

```
┌──────────────────────────── Browser / PWA (Vue 3 + Inertia) ───────────────────────────┐
│  UI Dashboard · Storyboard · Studio Penggabungan · Motion Player                         │
│  Render Engine (Canvas 2D + WebCodecs + mp4-muxer | fallback ffmpeg.wasm)                │
│  IndexedDB cache aset (gambar/audio) · Service Worker (PWA)                              │
└───────────────┬──────────────────────────────────────────────────────────┬──────────────┘
                │ HTTPS (Inertia/JSON) + SSE/WebSocket                      │ Signed URL
┌───────────────▼──────────────────────────┐                ┌──────────────▼──────────────┐
│ Laravel 12 (API + Inertia)                │                │ Object Storage (S3/MinIO/R2)│
│ Auth · Proyek · Katalog · Kredit · Admin  │                │ gambar, audio, klip, logo   │
│ Controller tipis → Service → Provider     │                └─────────────────────────────┘
└───────┬───────────────┬──────────────────┘
        │               │
┌───────▼──────┐  ┌─────▼─────────────────────────────┐   ┌──────────────────────────────┐
│ PostgreSQL   │  │ Redis: cache, session, queue,      │   │ Provider AI                  │
│ (data utama) │  │ rate limiter per-API-key, lock     │──▶│ Gemini (teks + TTS)          │
└──────────────┘  └─────┬─────────────────────────────┘   │ Cloudflare Workers AI (FLUX) │
                        │ Horizon workers                  │ Kie.ai (Z-Image, Video AI)   │
                        └─────────────────────────────────▶│ Midtrans/Moota (pembayaran)  │
                                                           └──────────────────────────────┘
```

### 4.1 Keputusan arsitektur
| # | Keputusan | Alasan |
|---|---|---|
| A1 | Panggilan AI dilakukan **server-side lewat queue** (bukan dari browser) | API key pengguna tidak terekspos ke klien; rate limit terkontrol |
| A2 | API key pengguna disimpan **terenkripsi** (`Crypt` + `APP_KEY`), tampil tersamar | Keamanan; sinkron antar perangkat |
| A3 | Rotasi key: `round-robin` + *cooldown* saat 429/quota | Memaksimalkan kuota gratis |
| A4 | Render MP4 di **browser** | Server tidak menanggung beban video; biaya rendah |
| A5 | Status generate dikirim via **SSE** (Laravel `StreamedResponse`) atau Reverb | Progress "[n/80]" realtime |
| A6 | Aset disimpan di object storage dengan **signed URL** | Aman & skalabel |
| A7 | Satu proyek = satu dokumen JSON `project_data` + tabel relasional untuk adegan/shot | Mudah simpan/muat ulang, mudah query |
| A8 | Semua provider AI di belakang **interface** (`TextProvider`, `ImageProvider`, `TtsProvider`, `VideoProvider`) | Mudah ganti model |

### 4.2 Stack & versi
| Lapisan | Pilihan |
|---|---|
| Backend | PHP 8.3, Laravel 12, Laravel Socialite (Google), Horizon, Pennant (feature flag) |
| Frontend | Vue 3 (Composition API, `<script setup>`), Inertia.js, Pinia, Tailwind CSS, VueUse |
| DB | PostgreSQL 16 (JSONB), Redis 7 |
| Storage | S3-compatible (Cloudflare R2 / MinIO) |
| Render | WebCodecs `VideoEncoder`/`AudioEncoder`, `mp4-muxer`, fallback `@ffmpeg/ffmpeg` |
| Pembayaran | Midtrans Snap (QRIS, VA) **atau** Moota (mutasi bank) |
| Observability | Sentry, Laravel Telescope (dev), log terstruktur JSON |
| CI | GitHub Actions: Pint, PHPStan (lvl 6), Pest, Vitest, build Vite |

---

## 5. Alur Pengguna End-to-End

### 5.1 Alur Konten Video AI
```
Login Google
  └─▶ Dashboard (tab Video AI)
        └─▶ [1] Pilih Niche (16 kartu, ada pencarian & badge)
              └─▶ [2] Isi topik + pilih bahasa naskah & suara
                    └─▶ Klik "Buat 3 Angle Ide Video"  (job: GenerateAngles)
                          └─▶ Tampil 3 kartu angle (judul, sudut pandang, hook 10 detik)
                                └─▶ "Pilih & Buat Video" → pilih durasi (1–30 menit)
                                      └─▶ job: GenerateScript → N adegan × 4 shot + paket SEO
                                            └─▶ Halaman Storyboard
                                                  ├─ Kunci Karakter (DNA)
                                                  ├─ Pilih Gaya Visual (16) & Suara (30)
                                                  ├─ Generate Massal (gambar + VO) dengan timer jeda
                                                  ├─ Per shot: edit prompt, generate/ganti/upload gambar
                                                  ├─ Per shot (opsional): Image-to-Video (kredit)
                                                  └─▶ Studio Penggabungan → Render MP4 → Unduh
```

### 5.2 Alur Konten Motion
```
Tab Motion → Pilih 1 dari 7 gaya
  └─▶ Mode "Dari Ide" atau "Naskah & Suara Sendiri"
        ├─ [1] Ide + durasi (±30 dtk … 3 menit) → Buat Naskah
        ├─ [2] Naskah (bisa diedit; penghitung kata ≈ durasi; maks 3 menit ≈ 380 kata)
        ├─ [3] Pilih suara → Buat Suara (audio player; "Buat Ulang Suara")
        ├─ Orientasi (9:16 / 16:9) + Subtitle (tampil/sembunyi) + catatan sutradara AI
        └─ [4] Buat Adegan → scene JSON → Pratinjau → Render MP4
```

### 5.3 Aturan bisnis lintas alur
| Kode | Aturan |
|---|---|
| BR-01 | Generate 3 angle, naskah, VO, dan gambar via Cloudflare = **0 kredit** (memakai API key pengguna). |
| BR-02 | Gambar Pro (Z-Image) = **1 kredit/gambar**. |
| BR-03 | Image-to-Video = biaya per model (lihat §13.7). |
| BR-04 | Render MP4: **2× gratis per hari** (reset 00:00 WIB). Render ke-3+ = **14 kredit**. |
| BR-05 | "Garansi Render" (opsional, per proyek): 14 kredit sekali bayar per proyek, render ulang gratis untuk proyek tsb. **[ASUMSI]** — konfirmasi apakah menggantikan atau melengkapi BR-04. |
| BR-06 | Kredit tidak pernah hangus. |
| BR-07 | Pengguna yang tidak memasang API key Gemini tidak dapat generate teks/VO (tampilkan panduan, bukan error mentah). |
| BR-08 | Jika kredit tidak cukup, jangan panggil provider; tampilkan modal Top-Up. |
| BR-09 | Kegagalan provider **tidak memotong kredit** (refund otomatis). |

---

## 6. Spesifikasi Fitur Detail

### F-01 Autentikasi & Akun
- Login **Google OAuth** (Socialite). Pengguna baru otomatis dibuat dengan saldo 4 kredit (konfigurabel `STUDIO_SIGNUP_CREDITS`).
- Tidak ada password/kode lisensi. Satu email = satu akun.
- Header menampilkan avatar, nama, tombol **Keluar**.
- Sesi disimpan di Redis; maksimal 5 perangkat aktif (sesi tertua dicabut).
- **Akseptansi:** login → redirect ke dashboard < 3 detik; pengguna terblokir (`is_banned`) melihat halaman penolakan.

### F-02 Header & Navigasi
Tombol header (urut): **Tutorial**, **Info Update**, **Install App**, **Saldo Kredit + Top Up**, **Proyek Saya (badge jumlah)**, **APIKey Google (badge n/10)**, **APIKey Cloudflare (badge n/10)**.
- Banner pengumuman (modal) dengan opsi "Mengerti & jangan tampilkan lagi" (disimpan per pengguna + versi pengumuman).
- Tombol melayang **Live Support** (link WhatsApp CS dari setting admin).

### F-03 Pemilihan Niche (Video AI)
- Grid 16 kartu: ikon, nama, deskripsi singkat, badge opsional (*Populer, Tinggi Retensi, Viral, High RPM, Trending, Nusantara*).
- Kotak pencarian (filter client-side by nama/deskripsi).
- Klik kartu → **Langkah 2**. Tombol **← Ganti Niche** kembali.
- Niche memengaruhi *system prompt* pembuat angle & naskah (lihat §12.3).

### F-04 Input Ide & 3 Angle
- Textarea topik (maks 300 karakter), chip **Contoh Cepat** (2 contoh per niche, dari seeder), dropdown **Bahasa Naskah & Suara** (≥ 13 bahasa, lihat §13.8).
- Tombol **Buat 3 Angle Ide Video** nonaktif bila topik kosong atau API key Gemini belum ada.
- Saat proses: tombol berubah "Merancang 3 Ide Video…", spinner + teks "Menganalisis topik & potensi retensi penonton…".
- Hasil: 3 kartu `ANGLE #n` berisi **judul**, **sudut pandang cerita**, **hook 10 detik pertama**, tombol **Pilih & Buat Video →**.
- Pilih angle → modal durasi: opsi **1, 3, 5, 8, 10, 15, 20, 30 menit** → lanjut F-05.
- **Akseptansi:** 3 angle muncul < 15 dtk (p90); output JSON tervalidasi skema; retry otomatis 1× bila JSON rusak.

### F-05 Generator Naskah & Storyboard
- Input: niche, topik, angle terpilih, durasi, bahasa.
- Output (JSON, lihat §12.4): judul, daftar adegan (maks **42**), tiap adegan = judul + narasi VO + **4 shot** (judul shot + prompt visual), plus **paket SEO**.
- Aturan jumlah: `jumlah_adegan = clamp(round(durasi_menit × 1.6), 3, 42)`; target kata narasi ≈ `130 kata/menit` untuk Bahasa Indonesia **[ASUMSI]**.
- Anti-repetisi: tiap adegan harus membawa subtopik berbeda (validator kemiripan sederhana pada ringkasan adegan).
- Generate **bertahap** (outline → per batch 6 adegan) untuk menghindari batas token dan timeout, dengan progress.
- Header halaman: judul "Naskah & Visual Storyboard (N Adegan)", tombol **Ubah Durasi**, **Simpan Projek Lengkap**, badge niche & durasi, tombol **Kembali ke Ide**.
- Panduan Cepat 4 langkah (bisa disembunyikan; status dismiss disimpan per pengguna).

### F-06 Paket SEO YouTube
- 3 **judul alternatif** (klik untuk memilih sebagai judul aktif), **deskripsi** (± 100 kata, CTA like/subscribe), **hashtag** (6–10), **prompt thumbnail** (rasio mengikuti pilihan, gaya mengikuti gaya visual aktif).
- Tiap blok punya tombol **Salin**; teks bisa diedit.
- Thumbnail dapat digenerate lewat tombol gambar yang sama dengan shot (Cloudflare / Pro / Tools Eksternal).

### F-07 Kunci Karakter (DNA)
- Panel lipat berisi 6 kolom: **Nama/Peran, Usia & Gender, Ciri Wajah & Rambut, Postur Tubuh, Pakaian Khas, Detail Tambahan**, plus **Foto Referensi** (opsional, jpg/png ≤ 5 MB).
- Tombol **Terapkan DNA ke Semua Shot**: menyisipkan blok `CHARACTER LOCK` ke awal setiap `image_prompt` (idempoten; ganti blok lama, jangan menumpuk).
- Jika model gambar mendukung referensi (Pro/Kie.ai), kirim foto sebagai `reference_image`. Untuk FLUX via Cloudflare, hanya teks **[ASUMSI]**.
- Contoh blok yang disisipkan:
  `Karakter utama: {nama}, {usia_gender}, {wajah_rambut}, {postur}, mengenakan {pakaian}, {detail}. Pertahankan wajah dan pakaian identik di seluruh gambar.`

### F-08 Gaya Visual (16) & Karakter Suara (30)
- Grid 16 kartu gaya; satu aktif (default **Sinematik Realistis**). Mengganti gaya **tidak** menghapus gambar yang sudah ada; hanya memengaruhi generate berikutnya (tawarkan "Terapkan ke prompt semua shot").
- Dropdown suara dikelompokkan **Pria (15)** dan **Wanita (15)**; tiap opsi: `Nama • Karakter (Kategori konten)`. Ada kolom **Gaya Bicara Tambahan** (opsional) dan teks preset akustik.
- Tombol **Dengar Contoh** (sampel audio statis per suara, dibuat sekali lewat TTS lalu di-cache) **[ASUMSI — fitur tambahan]**.

### F-09 Generate Massal (Gambar + VO)
- Kontrol: **Count Timer jeda** (5/10/15/20 detik, default 10), **rasio** (16:9, 9:16, 1:1, 4:3), ringkasan gaya & suara aktif.
- Checklist per adegan: `Voice Over`, `Shot 1..4`; tombol massal: **Checklist Semua (n)**, **Hapus Semua**, **Checklist yang Belum Jadi Saja**, **Hanya Gambar**, **Hanya Voice Over**; **Pilih 1 Adegan**.
- Tombol **Mulai Generate Otomatis (X VO + Y Gambar • Jeda Ns)** → progress `[k/n] Membuat …`, tombol **Hentikan Proses**.
- Eksekusi di server: job per item dengan *rate limiter* per API key + jeda; urutan: VO adegan 1 → gambar shot 1..4 → adegan 2 …; item gagal ditandai dan **dilanjutkan** (tidak menghentikan batch), ringkasan akhir menampilkan yang gagal + tombol **Coba Ulang yang Gagal**.
- Pemilih jalur gambar default: **Cloudflare (gratis)**. Opsi lain (Pro) hanya per-shot manual atau pilihan batch dengan peringatan biaya.
- **Akseptansi:** pengguna menutup tab → job tetap jalan; saat dibuka kembali progress tersinkron; tidak ada item diproses ganda (idempotency key).

### F-10 Kartu Adegan & Shot
Per adegan (lipat/buka): nomor, judul, status **Audio VO Siap**, navigasi **Adegan berikutnya / Ke Bawah**.
- **Naskah VO:** textarea bisa diedit, **Ikut Generate Otomatis** (checkbox), **Salin Naskah**, kolom **instruksi emosi suara** (mis. "dramatis, berbisik misterius"), tombol **Hasilkan Audio Voice Over**, audio player + **Download Audio**.
- **4 Visual Shot** (tab *Semua Shot / Shot 1–4*): per shot → checklist, judul, **Upload Gambar**, **Salin Prompt Gambar**, **Generate Gambar ke Video**, textarea prompt (label "otomatis diterjemahkan ke Bahasa Inggris detail"), pemilih rasio, tiga tombol generate (lihat F-11), status/galeri hasil, error inline.
- Pintasan sticky: **Lompat ke Adegan…**, **Lipat Semua**, **Buka Semua**, **Lompat ke Penggabungan Video**, **Atas**.

### F-11 Tiga Jalur Pembuatan Gambar
| Jalur | Biaya | Implementasi |
|---|---|---|
| **Gratis — Cloudflare Workers AI** (FLUX, rotasi ≤ 10 key) | 0 kredit | `CloudflareImageProvider` |
| **Pro — Z-Image** (kualitas tinggi) | 1 kredit | `KieImageProvider` |
| **Tools Eksternal (Flow)** | 0 | Salin prompt + buka tab eksternal; pengguna mengunggah hasilnya |
- Prompt dikirim dalam **Bahasa Inggris**: server menerjemahkan + memperkaya prompt sekali (`prompt_en`), disimpan, bisa diedit.
- Tombol `i` per jalur membuka popover penjelasan biaya/limit.
- Error provider ditampilkan apa adanya **dalam bahasa Indonesia ramah** (mis. "Saldo provider habis", "Kuota harian key habis, mencoba key berikutnya…"), detail teknis di *log admin*, bukan UI pengguna.

### F-12 Image-to-Video (per shot)
- Panel **Generate Gambar ke Video**: prompt video (kamera • karakter • aksi kinetik; otomatis dari prompt gambar, bisa diedit, **Salin Prompt Video**), rasio (16:9 / 9:16), durasi **5 detik**, saldo + **Top Up**.
- Daftar model + biaya (lihat §13.7). Mode **Text-to-Video** bila belum ada gambar (dengan peringatan konsistensi).
- Tombol **Render Gambar Jadi Video (Model • N Kredit)**; status antrean → proses → selesai (polling/SSE); hasil klip menggantikan gambar statis di timeline.
- **Tools lain gratis** (4 AI generator eksternal): kartu tautan + **Auto-Salin** prompt ke clipboard saat tombol **Buka Generator** diklik.
- Refund otomatis bila job gagal/timeout (> 10 menit).

### F-13 Studio Penggabungan (Video Editor & Merger)
1. **Rasio output:** 16:9 (1280×720), 9:16 (720×1280), 1:1 (1080×1080), 4:5 (864×1080), 4:3 (960×720). Mode **Full Layar (Cover)** atau **Utuh + Latar Blur (Fit)**.
2. **Subtitle:** 15 gaya (§13.5), ukuran (Kecil/Sedang/Besar), posisi (Bawah/Tengah/Atas), ON/OFF. Sumber: narasi VO dipecah per kalimat, durasi proporsional terhadap audio.
3. **Filter warna** (dropdown, §13.6), **Vignette** (ON/OFF).
4. **Musik latar (BGM):** Auto-Match berdasarkan niche, pilih dari pustaka, **Upload MP3**, tombol **Tes**, slider volume (default 35%).
5. **Daftar klip berurutan** ("Urutan Bahan, Media & Efek Per Shot" — n klip): per klip → status (*Kosong/Gambar/Video*), efek kamera (Zoom In/Out, Pan Kiri/Kanan, Tilt Atas/Bawah cepat/lambat, Diam), overlay (partikel debu & bokeh, kilau cahaya/flare, rintik hujan & ember, salju, kunang-kunang, tidak ada), **Upload Visual**, **Ganti/Upload Voice**; tombol **Set Efek Kamera Semua Klip**.
6. **Watermark:** Tanpa / Teks / Upload Logo (PNG transparan; posisi & opasitas).
7. **Pratinjau:** pemutar canvas dengan kontrol Putar, Prev/Next, Reset, seek, mute, waktu `mm:ss / mm:ss`, label "Adegan x • Klip y / n". Opsi **Sembunyikan Pemutar (Hemat RAM)**.
8. **Render & Download MP4:** tombol menampilkan sisa kuota gratis hari ini; progress persen; hasil diunduh ke perangkat (`showSaveFilePicker` / anchor download).
9. **Mode Akses Mandiri:** semua fitur studio ini dapat dipakai dengan **materi unggahan sendiri** (gambar/video + audio dari luar) tanpa memakai kredit generate; hanya kuota render yang berlaku.
- Durasi klip = `durasi_audio_adegan / jumlah_shot_adegan` (min 2 detik); bila klip video asli lebih pendek, di-*loop/freeze* otomatis; bila lebih panjang, di-*trim*.

### F-14 Konten Motion (tab kedua)
- **7 gaya**: Kartun Flat, Whiteboard Sketch, Stickman, Stickman Manusia Purba, Paper Cut, Peta Sejarah, Kinetic Typography. Tiap gaya = *renderer* kanvas/SVG sendiri + *template adegan* + *prompt sutradara AI* sendiri.
- Panel kiri: tab **Dari Ide / Naskah & Suara Sendiri**; 4 langkah (ide → naskah → suara → adegan); durasi (±30 dtk, ±1, ±2, ±3 menit); orientasi; subtitle; catatan sutradara.
- Penghitung kata: `"{n} kata ≈ {durasi}  (maks. 3 menit ≈ 380 kata)"` (≈127 kata/menit).
- **Buat Suara** → audio disimpan, tombol berubah menjadi **Buat Ulang Suara**; durasi audio menentukan durasi total.
- **Buat Adegan** → AI menghasilkan **scene JSON** (§12.6) divalidasi + *auto-fix* ("n penyesuaian otomatis", dapat dibuka untuk melihat log).
- Panel kanan: pratinjau 9:16/16:9, **Putar pratinjau**, **Render MP4**, **Daftar adegan (n)**, **Edit rencana adegan (JSON)** untuk pengguna mahir.
- Render Motion mengikuti kuota render yang sama (BR-04).
- Mode "Naskah & Suara Sendiri": pengguna menempel naskah + mengunggah audio (mp3/wav/m4a ≤ 20 MB); sistem menyelaraskan adegan ke audio dengan estimasi proporsional kata **[ASUMSI]** (opsional Fase 5: forced alignment).

### F-15 Manajemen API Key
**Google (Gemini)** — modal "Pengaturan APIKey Google (Gemini)":
- Panduan 5 langkah + tombol **Buka Google AI Studio**, tombol **Video Tutorial**.
- Input key + **Tes Koneksi** (panggilan ringan `models.list` atau generate 1 token) + **Verifikasi & Simpan Key**.
- Daftar slot (n/10): `Slot #n • AIza…XVwg • VALID & Aktif` + tombol **Tes** & **Hapus**.
- Panel **Estimasi Kuota Harian Gratis & Rekomendasi Jumlah API Key** (tabel statis dari setting admin).

**Cloudflare Worker (Workers AI)** — modal serupa; field **Account ID** + **API Token**; uji dengan satu generate gambar kecil. **[ASUMSI]** memakai REST Workers AI; bila produk referensi memakai Worker kustom milik pengguna, sediakan opsi "URL Worker kustom" + secret.
- Aturan: key dienkripsi, divalidasi sebelum disimpan, duplikat ditolak, maksimal 10 per jenis, rotasi otomatis saat limit; badge header `n/10`.

### F-16 Proyek Saya
- Daftar kartu proyek: judul, niche/gaya, durasi, jumlah adegan, progres (% aset siap), tanggal, thumbnail.
- Aksi: **Buka, Duplikat, Ganti Nama, Hapus (soft delete 30 hari), Ekspor JSON, Impor JSON**.
- **Simpan Projek Lengkap** menyimpan: naskah, prompt, pengaturan, referensi aset (bukan blob). *Autosave* tiap 20 detik + saat berpindah halaman.
- Batas penyimpanan per pengguna (default 2 GB, konfigurabel); tampilkan indikator.

### F-17 Kredit, Top-Up & Kuota Render
- Modal **Top Up Saldo Kredit**: 4 paket, metode pembayaran (QRIS, VA bank, e-wallet via Midtrans), status & riwayat, rincian pemakaian kredit.
- Saldo realtime di header; setiap perubahan saldo tercatat di `credit_ledger` (immutable).
- Notifikasi WhatsApp/email saat top-up sukses (opsional, integrasi WAResponder/Fonnte).

### F-18 PWA & Bantuan
- Manifest + service worker (cache shell, offline halaman informasi). Tombol **Install App** memakai event `beforeinstallprompt`; tampilkan petunjuk manual untuk iOS.
- **Pusat Bantuan:** 14 panduan (FAQ) dengan filter topik (*Fitur & Alur, APIKey & Kuota, Kredit & Render, Akses & Akun, Teknis & PWA*), tombol Buka/Tutup Semua, Ketentuan Penggunaan.
- Seluruh isi FAQ **ditulis ulang sendiri** dan dikelola dari admin (tabel `faqs`).

### F-19 Panel Admin
Dashboard ringkas, Pengguna (cari/blokir/beri kredit), Transaksi, Proyek (metadata saja), Katalog (niche, gaya, suara, subtitle, BGM, model video), FAQ, Pengumuman, Setting (harga, kuota, link CS), Log Provider, Feature flag.

---

## 7. Skema Database (PostgreSQL)

> Konvensi: `id` = `bigIncrements`; `uuid` untuk entitas yang diekspos di URL; semua tabel punya `created_at`, `updated_at`; soft delete bila disebut. Uang/kredit memakai integer (tanpa desimal).

### 7.1 Pengguna & akses
```sql
users (
  id, uuid unique, google_id unique, name, email unique, avatar_url,
  role varchar(16) default 'user',           -- user | admin
  credit_balance int default 0,              -- cache dari ledger
  is_banned bool default false, banned_reason text null,
  locale varchar(5) default 'id',
  last_login_at timestamptz null, last_seen_ip inet null,
  storage_used_bytes bigint default 0
)
user_api_keys (
  id, user_id fk, provider varchar(24),      -- gemini | cloudflare
  slot smallint,                             -- 1..10
  label varchar(60) null,
  secret_encrypted text,                     -- Crypt::encryptString(json)
  secret_hint varchar(24),                   -- 'AIza…XVwg'
  status varchar(16) default 'valid',        -- valid | invalid | cooldown | disabled
  cooldown_until timestamptz null,
  fail_count int default 0, last_used_at timestamptz null, last_error text null,
  unique (user_id, provider, slot)
)
user_preferences (
  id, user_id fk unique, dismissed_announcement_version int default 0,
  hide_quickguide bool default false, default_voice_slug varchar(40) null,
  default_visual_style_slug varchar(40) null, default_gap_seconds smallint default 10,
  default_aspect varchar(8) default '16:9'
)
```

### 7.2 Katalog (di-seed, dikelola admin)
```sql
niches (id, slug unique, name, description, icon, badge null, sort smallint, is_active bool,
        system_prompt text, example_topics jsonb)
motion_styles (id, slug unique, name, tagline, description, sample_image_path, renderer varchar(40),
               director_prompt text, is_active bool, sort smallint)
visual_styles (id, slug unique, name, icon, description, prompt_suffix text, thumbnail_suffix text,
               is_active bool, sort smallint)
voices (id, slug unique, display_name, persona, category, gender varchar(8),
        provider varchar(16) default 'gemini', provider_voice varchar(40),
        style_prompt text, sample_audio_path null, is_active bool, sort smallint)
subtitle_styles (id, slug unique, name, badge null, description, css jsonb, canvas jsonb, sort smallint)
camera_effects (id, slug unique, name, params jsonb)
overlay_effects (id, slug unique, name, params jsonb)
color_filters (id, slug unique, name, params jsonb)
bgm_tracks (id, slug unique, name, mood, niche_slugs jsonb, file_path, duration_sec int, license text)
languages (id, code unique, name, native_name, tts_lang_code, is_active bool, sort smallint)
ai_models (id, slug unique, kind varchar(16),     -- text | tts | image | video
           provider varchar(24), provider_model varchar(120), label, note null,
           credit_cost int default 0, duration_sec smallint null, is_default bool, is_active bool,
           params jsonb)
credit_packages (id, slug unique, name, credits int, price_idr int, badge null, perks jsonb, sort smallint, is_active bool)
faqs (id, topic varchar(24), question, answer_md text, sort smallint, is_active bool)
announcements (id, version int, title, body_md, cta jsonb, is_active bool, published_at)
site_settings (key varchar(80) primary key, value jsonb)
```

### 7.3 Proyek
```sql
projects (
  id, uuid unique, user_id fk, type varchar(8),             -- video | motion
  title, niche_id fk null, motion_style_id fk null,
  topic text, language_code varchar(8), duration_minutes numeric(4,1),
  chosen_angle jsonb null, angles jsonb null,
  visual_style_id fk null, voice_id fk null, voice_style_note text null,
  aspect_ratio varchar(8) default '16:9',
  character_dna jsonb null, character_ref_asset_id fk null,
  seo jsonb null,                                            -- {titles[], description, hashtags[], thumbnail_prompt}
  render_settings jsonb null,                                -- rasio output, subtitle, filter, bgm, watermark
  status varchar(16) default 'draft',                        -- draft | scripted | assets | rendered
  progress_pct smallint default 0, thumbnail_asset_id null,
  deleted_at timestamptz null
)
scenes (
  id, project_id fk, position smallint, title, narration text, emotion_note text null,
  voice_asset_id fk null, voice_duration_ms int null, voice_status varchar(12) default 'empty',
  unique (project_id, position)
)
shots (
  id, scene_id fk, position smallint,                        -- 1..4
  title, image_prompt text, image_prompt_en text null, video_prompt text null,
  image_asset_id fk null, video_asset_id fk null, user_asset_id fk null,
  image_status varchar(12) default 'empty', video_status varchar(12) default 'empty',
  camera_effect varchar(40) default 'zoom_in', overlay_effect varchar(40) default 'none',
  duration_ms int null, last_error text null,
  unique (scene_id, position)
)
motion_plans (id, project_id fk unique, plan jsonb, audio_asset_id fk null, audio_duration_ms int null,
              auto_fix_log jsonb null, version int default 1)
assets (
  id, uuid unique, user_id fk, project_id fk null, kind varchar(12),   -- image|audio|video|logo|ref|bgm|render
  disk varchar(16), path text, mime varchar(80), size_bytes bigint,
  width int null, height int null, duration_ms int null,
  source varchar(24),                                        -- cloudflare|kie|upload|tts|external
  meta jsonb null, deleted_at timestamptz null
)
```

### 7.4 Antrean & generate
```sql
generation_batches (
  id, uuid unique, project_id fk, user_id fk, status varchar(12),        -- queued|running|paused|done|cancelled
  gap_seconds smallint, total int, done int default 0, failed int default 0,
  started_at, finished_at null
)
generation_jobs (
  id, uuid unique, batch_id fk null, project_id fk, user_id fk,
  type varchar(24),                          -- angles|script|tts|image|video|translate_prompt|motion_plan
  target_type varchar(16) null, target_id bigint null,
  provider varchar(24), model_slug varchar(60),
  payload jsonb, result jsonb null,
  status varchar(12) default 'queued',       -- queued|running|succeeded|failed|cancelled|refunded
  attempts smallint default 0, idempotency_key varchar(80) unique,
  credit_cost int default 0, credit_ledger_id fk null,
  error_code varchar(40) null, error_message text null,
  api_key_id fk null, started_at null, finished_at null
)
```

### 7.5 Kredit & pembayaran
```sql
credit_ledger (                               -- append-only
  id, user_id fk, delta int, balance_after int,
  reason varchar(40),                         -- signup|topup|image_pro|video_ai|render_extra|render_guarantee|refund|admin_adjust
  ref_type varchar(24) null, ref_id bigint null, note text null, created_by fk null
)
topup_orders (
  id, uuid unique, user_id fk, package_id fk, credits int, amount_idr int,
  status varchar(12) default 'pending',      -- pending|paid|expired|failed|cancelled
  gateway varchar(16), gateway_ref varchar(80) null, payment_method varchar(24) null,
  payment_url text null, paid_at null, expires_at, raw_payload jsonb null
)
render_usage (id, user_id fk, project_id fk, rendered_on date, was_free bool, credit_ledger_id fk null,
              output_aspect varchar(8), duration_ms int, created_at)
project_render_guarantee (id, project_id fk unique, user_id fk, credit_ledger_id fk, paid_at)
```

### 7.6 Indeks penting
`generation_jobs(status, created_at)`, `generation_jobs(batch_id)`, `shots(scene_id)`, `assets(project_id, kind)`, `credit_ledger(user_id, id desc)`, `render_usage(user_id, rendered_on)`, `user_api_keys(user_id, provider, status)`.

---

## 8. Kontrak API (Inertia + JSON)

Semua endpoint di bawah middleware `auth`, `throttle:api`, `banned`. Respons error baku:
```json
{ "message": "Kuota key habis, mencoba key berikutnya…", "code": "KEY_QUOTA", "retryable": true }
```

| Metode | Path | Fungsi |
|---|---|---|
| GET | `/auth/google/redirect`, `/auth/google/callback` | OAuth |
| POST | `/logout` | Keluar |
| GET | `/dashboard` | Halaman utama (Inertia) |
| GET | `/api/catalog` | Niche, gaya, suara, bahasa, subtitle, efek, model, paket (cache 10 mnt) |
| GET/POST/DELETE | `/api/keys/{provider}` | Daftar/tambah/hapus key |
| POST | `/api/keys/{provider}/test` | Uji koneksi (body: key atau slot) |
| GET | `/api/projects` | Daftar proyek |
| POST | `/api/projects` | Buat proyek (type, niche, topic, language) |
| GET/PATCH/DELETE | `/api/projects/{uuid}` | Detail / ubah / hapus |
| POST | `/api/projects/{uuid}/duplicate` | Duplikat |
| GET | `/api/projects/{uuid}/export` | Ekspor JSON |
| POST | `/api/projects/import` | Impor JSON |
| POST | `/api/projects/{uuid}/angles` | Job: buat 3 angle |
| POST | `/api/projects/{uuid}/script` | Job: buat naskah (body: angle_index, duration_minutes) |
| PATCH | `/api/scenes/{id}` | Ubah naskah/judul/emosi |
| PATCH | `/api/shots/{id}` | Ubah prompt/efek |
| POST | `/api/projects/{uuid}/character-dna` | Simpan & terapkan DNA |
| POST | `/api/scenes/{id}/voice` | Job: TTS adegan |
| POST | `/api/shots/{id}/image` | Job: gambar (body: route = cloudflare\|pro, aspect) |
| POST | `/api/shots/{id}/video` | Job: image-to-video (body: model_slug, duration) |
| POST | `/api/shots/{id}/upload` | Unggah gambar/klip |
| POST | `/api/projects/{uuid}/batches` | Mulai generate massal |
| POST | `/api/batches/{uuid}/cancel` | Hentikan |
| POST | `/api/batches/{uuid}/retry-failed` | Ulangi yang gagal |
| GET | `/api/batches/{uuid}/stream` | **SSE** progres |
| GET | `/api/jobs/{uuid}` | Status satu job |
| POST | `/api/projects/{uuid}/motion/plan` | Job: buat scene JSON |
| POST | `/api/projects/{uuid}/motion/voice` | Job: TTS Motion |
| PUT | `/api/projects/{uuid}/motion/plan` | Simpan JSON hasil edit manual (validasi skema) |
| POST | `/api/render/authorize` | Minta izin render → `{allowed, free_left, cost}` |
| POST | `/api/render/complete` | Lapor render selesai (potong kuota/kredit) |
| GET | `/api/credits` | Saldo + riwayat |
| POST | `/api/topups` | Buat order → `payment_url` |
| GET | `/api/topups` | Riwayat order |
| POST | `/webhooks/midtrans` | Notifikasi pembayaran (verifikasi signature) |
| GET | `/api/assets/{uuid}/url` | Signed URL (5 mnt) |

**Aturan `render/authorize`:** hitung `free_left = 2 − render_usage(hari ini, was_free=true)`; bila `free_left > 0` → izinkan gratis; bila proyek punya *garansi* → izinkan 0 kredit; selain itu cek saldo ≥ 14 → izinkan. `render/complete` menerima `authorize_token` (JWT 30 mnt) agar tidak dapat dipalsukan/ditagih ganda.

---

## 9. Integrasi Provider AI

### 9.1 Interface (PHP)
```php
interface TextProvider  { public function generateJson(string $system, string $user, array $schema, ApiKey $key): array; }
interface TtsProvider   { public function synthesize(string $text, Voice $voice, ?string $styleNote, string $langCode, ApiKey $key): AudioResult; }
interface ImageProvider { public function generate(string $promptEn, string $aspect, ?string $refImageUrl, ?ApiKey $key): ImageResult; }
interface VideoProvider { public function submit(string $imageUrl, string $promptEn, string $model, int $seconds, string $aspect): string; /* task id */
                          public function poll(string $taskId): VideoStatus; }
```

### 9.2 Gemini (teks + TTS) — `GeminiProvider`
- Teks: `POST https://generativelanguage.googleapis.com/v1beta/models/{model}:generateContent` dengan `responseMimeType: application/json` + `responseSchema`. Default model dari `ai_models` (kind=text) **[ASUMSI: verifikasi nama model terbaru]**.
- TTS: model TTS Gemini dengan `responseModalities: ["AUDIO"]` + `speechConfig.voiceConfig.prebuiltVoiceConfig.voiceName`. Output PCM 24 kHz mono 16-bit → bungkus WAV (header 44 byte) lalu simpan; opsional konversi MP3 via FFmpeg server bila ukuran besar.
- Gaya bicara: awali teks dengan instruksi, mis. `Bacakan dengan gaya {style_prompt}. {catatan_pengguna}:\n\n{narasi}`.
- Batasi satu permintaan TTS ≤ ~900 kata; narasi lebih panjang **dipecah per kalimat/paragraf** lalu digabung (crossfade 30 ms).
- Penanganan error: `429` / `RESOURCE_EXHAUSTED` → tandai key `cooldown` (default 60 detik; kuota harian → hingga 00:00 PT), pilih key berikutnya, coba ulang (maks 3 key per job).

### 9.3 Cloudflare Workers AI (gambar gratis) — `CloudflareImageProvider`
- `POST https://api.cloudflare.com/client/v4/accounts/{account_id}/ai/run/@cf/black-forest-labs/flux-1-schnell` dengan `{prompt, steps}`; respons base64 → simpan ke storage. **[ASUMSI]** model & parameter: verifikasi dokumentasi. Rasio non-kotak: generate lalu *crop/resize* di server (Intervention Image/Imagick) bila model tidak mendukung rasio langsung.
- Rotasi key: ambil key `valid` dengan `last_used_at` tertua; limiter Redis `key:{id}:rpm` (default 6/menit, konfigurabel) + jeda batch.

### 9.4 Kie.ai (Pro Image & Video AI) — `KieImageProvider`, `KieVideoProvider`
- Memakai **API key platform** (milik Anda, bukan pengguna) dari `.env` `KIE_API_KEY`. Biaya ke pengguna = kredit (§13.7).
- Pola asinkron: `submit` → `taskId` → `poll` tiap 5 dtk (maks 10 mnt) atau webhook callback bila tersedia. Endpoint & payload **harus dicocokkan dengan dokumentasi Kie.ai saat implementasi** **[ASUMSI]**.
- **Selalu pantau saldo provider**: command terjadwal `provider:balance` tiap 15 menit → bila < ambang, kirim alert admin dan **nonaktifkan otomatis** tombol Pro (feature flag) agar pengguna tidak melihat error "credits insufficient" mentah.

### 9.5 Pola kredit pada job berbayar (transaksional)
```
1. DB::transaction: kunci baris user (SELECT … FOR UPDATE) → cek saldo → insert credit_ledger(delta=-cost)
   → buat generation_job(status=queued, credit_ledger_id)
2. Worker menjalankan provider
3. sukses → status=succeeded
   gagal/timeout → insert credit_ledger(delta=+cost, reason=refund) + status=refunded
```
Idempotency key = `sha1(user_id|target|prompt|model|minute)` mencegah klik ganda.

### 9.6 Rate limiting & batch
- Redis `Limiter` per `api_key_id`; job `GenerateAssetJob` memanggil `release($gap)` bila limiter penuh.
- Batch menjadwalkan job berurutan dengan `delay = index × gap_seconds / jumlah_key_aktif` (lebih banyak key → batch lebih cepat).
- Horizon queue: `ai-text` (3 worker), `ai-tts` (3), `ai-image` (5), `ai-video` (5), `default` (3).

---

## 10. Render Engine di Browser

### 10.1 Pipeline
```
Timeline (klip berurutan) ─▶ Compositor Canvas 2D (per frame)
   gambar/video → cover|fit+blur → efek kamera (transform) → filter warna → overlay partikel → vignette
   → subtitle → watermark
Audio: OfflineAudioContext → mix(VO adegan berurutan + BGM ducking) → AudioEncoder (AAC)
Frame: VideoEncoder (H.264, 30 fps, bitrate adaptif) → mp4-muxer → Blob → unduh
```
### 10.2 Parameter
| Rasio | Resolusi | Bitrate video |
|---|---|---|
| 16:9 | 1280×720 | 4 Mbps |
| 9:16 | 720×1280 | 4 Mbps |
| 1:1 | 1080×1080 | 5 Mbps |
| 4:5 | 864×1080 | 4 Mbps |
| 4:3 | 960×720 | 3,5 Mbps |
- FPS 30. Audio AAC 128 kbps stereo 44,1 kHz. BGM *ducking* −12 dB saat VO berbunyi (envelope 200 ms).
- Transisi default antar klip: *crossfade* 400 ms (opsi: potong langsung).
- Efek kamera (Ken Burns): interpolasi `easeInOutSine`, zoom 1.0→1.15, pan ±6% lebar, tilt ±6% tinggi; "Cepat" = skala 1,5×.

### 10.3 Strategi memori & kompatibilitas
- Muat aset **berurutan** (preload 2 klip ke depan), buang `ImageBitmap` setelah selesai; mode **Hemat RAM** menyembunyikan pemutar pratinjau.
- Deteksi fitur: `VideoEncoder.isConfigSupported`. Jika tidak ada → fallback `ffmpeg.wasm` (lebih lambat, batasi ≤ 5 menit) atau tawarkan **render server** (Fase 5, memakai kredit).
- Wake Lock API agar layar tidak mati saat render; peringatan "jangan tutup tab". Progres tersimpan agar bisa dilanjutkan bila memungkinkan (render per adegan lalu *concat* **[ASUMSI — Fase 5]**).
- Uji perangkat target: Android Chrome (RAM 4 GB), desktop Chrome/Edge, Safari 17+ (WebCodecs parsial).

### 10.4 Subtitle
- Pecah narasi → kalimat → *chunk* ≤ 42 karakter/baris, maks 2 baris. Waktu tiap chunk proporsional jumlah karakter terhadap `voice_duration_ms` adegan.
- 15 gaya didefinisikan sebagai objek `{font, weight, fill, stroke, box:{color,radius,padding}, shadow, uppercase, highlightWord}` agar sama persis di pratinjau (CSS) dan render (canvas).

---

## 11. Motion Engine

### 11.1 Skema Scene JSON (v1)
```json
{
  "version": 1,
  "style": "stickman",
  "orientation": "9:16",
  "fps": 30,
  "palette": { "bg": "#FFF1D6", "accent": "#FFC400", "ink": "#1B1B1B" },
  "scenes": [
    {
      "id": "s1",
      "start_ms": 0,
      "duration_ms": 5200,
      "title_big": "STANDAR UTAMA SOSOK AYAH",
      "title_small": "",
      "narration": "Ayah selalu menjadi standar utama bagi anak perempuan…",
      "subtitle": "Ayah selalu menjadi standar utama",
      "background": { "preset": "ruang_tamu", "variant": 1 },
      "actors": [
        { "id": "a1", "type": "stickman", "variant": "dewasa", "pos": [0.65, 0.78], "scale": 1.2,
          "expression": "datar", "action": "berdiri", "props": ["kacamata"] },
        { "id": "a2", "type": "stickman", "variant": "anak", "pos": [0.28, 0.82], "scale": 0.6,
          "expression": "senang", "action": "melambai", "props": ["topi_biru"] }
      ],
      "objects": [ { "type": "tanaman", "pos": [0.12, 0.8] }, { "type": "sofa_pink", "pos": [0.5, 0.82] } ],
      "camera": { "move": "zoom_in_pelan" },
      "transition_in": "fade",
      "sfx": []
    }
  ]
}
```
- Validasi dengan JSON Schema (Ajv di klien, `opis/json-schema` di server). Properti tak dikenal dibuang; nilai di luar rentang di-*clamp* dan dicatat ke `auto_fix_log` ("n penyesuaian otomatis").
- Durasi adegan = proporsi kata narasi × `audio_duration_ms`; jumlah adegan ≈ `durasi_detik / 5` (rentang 3–7 detik).

### 11.2 Renderer per gaya
| Gaya | Teknik | Kata kunci prompt sutradara |
|---|---|---|
| Kartun Flat | SVG layer + tween (GSAP) | ilustrasi pastel bergaris tepi, tokoh & benda hidup |
| Whiteboard Sketch | Path *stroke-dashoffset* (animasi gambar tangan) + font tulisan | papan kapur/putih, arsiran, kata kunci berwarna |
| Stickman | Rig stickman 2D (sendi) + ekspresi wajah + judul besar | kepala putih, ekspresi datar lucu, judul pancing |
| Stickman Manusia Purba | Rig sama + aset gua/api/mamut | kulit hewan, kapak batu, gua |
| Paper Cut | Layer berbayang + gerak stop-motion (12 fps terkuantisasi) | potongan karton, paku keling |
| Peta Sejarah | Peta raster/vektor + kamera terbang + rute animasi + pita tahun | perkamen, wilayah menyala, ikon lokasi |
| Kinetic Typography | Teks per kata sinkron audio (word timestamps) | kata kunci beda font/warna/garis bawah |
- Semua aset ilustrasi (rig, latar, ikon) **dibuat/dibeli sendiri** (SVG). Jangan menyalin aset produk referensi.
- Tiap renderer mengimplementasikan `draw(ctx, t, scene)` murni (tanpa efek samping) sehingga pratinjau dan render memakai kode yang sama.

---

## 12. Prompt AI (Template)

### 12.1 Prinsip
- Semua output **JSON ketat** dengan `responseSchema`. Tolak (retry 1×) bila gagal validasi.
- Bahasa output mengikuti `language_code`; **prompt visual selalu diterjemahkan ke Bahasa Inggris** untuk model gambar.
- Hindari: ujaran kebencian, konten seksual eksplisit, kekerasan grafis, tokoh nyata dalam situasi menyesatkan, klaim medis/keuangan pasti. Untuk niche sensitif (Islami, Kesehatan, Berita) tambahkan *guardrail* (§12.3).

### 12.2 Prompt: 3 Angle
```
SYSTEM: Kamu produser konten YouTube senior untuk niche "{niche.name}". {niche.system_prompt}
Tugas: dari topik pengguna, rancang TEPAT 3 angle video yang berbeda secara pendekatan.
Keluaran JSON: {"angles":[{"title":"≤75 karakter, memancing klik namun jujur",
 "perspective":"2–3 kalimat sudut pandang","hook":"1–2 kalimat pembuka 10 detik pertama, kuat & spesifik"}]}
Bahasa: {language.name}. Jangan mengarang fakta spesifik (angka/tahun) kecuali pasti benar.
USER: Topik: {topic}
```

### 12.3 Guardrail per niche (ringkas)
| Niche | Guardrail |
|---|---|
| Kisah Islami & Hikmah | Gunakan sumber umum yang dikenal; tidak mengarang hadis/ayat; lafal "SAW" mengikuti konvensi; tidak menghukumi/mengkafirkan; hindari visual wajah nabi/sahabat (gunakan siluet/simbol) |
| Kesehatan & Gaya Hidup | Edukasi umum, bukan diagnosis/resep; sertakan saran konsultasi tenaga medis |
| Berita & Geopolitik | Netral, sebut ketidakpastian, hindari hasutan |
| Horor & Mistis | Atmosfer, tanpa gore eksplisit |
| Dongeng & Anak | Ramah anak, pesan moral jelas |
| Bisnis & Keuangan | Bukan nasihat investasi; hindari janji hasil |

### 12.4 Prompt: Naskah (per batch)
```
SYSTEM: Penulis naskah dokumenter YouTube. Niche: {niche.name}. Gaya visual: {style.name}.
Judul terpilih: {angle.title}. Sudut pandang: {angle.perspective}. Hook: {angle.hook}.
Durasi total: {minutes} menit → {n_scenes} adegan, ±{words_per_scene} kata narasi/adegan.
Aturan: adegan 1 memakai hook; tiap adegan membahas subtopik BERBEDA (tanpa pengulangan);
transisi mengalir; adegan terakhir berisi penutup + ajakan like/subscribe singkat.
Tiap adegan WAJIB punya 4 shot berurutan (establishing → detail → aksi → penutup visual),
tiap shot: judul pendek + prompt visual 1–2 kalimat deskriptif (subjek, aksi, lokasi, cahaya, komposisi),
TANPA teks/tulisan dalam gambar, TANPA nama merek, konsisten dengan era/lokasi cerita.
Keluaran: {"scenes":[{"index":int,"title":str,"narration":str,"shots":[{"title":str,"visual_prompt":str}]}]}
Batch: tulis adegan {from}–{to}. Ringkasan adegan sebelumnya: {previous_summary}
```
**Paket SEO** (panggilan terpisah setelah naskah): 3 judul ≤ 70 karakter, deskripsi ~100 kata (ringkasan + CTA), 6–10 hashtag, prompt thumbnail (`rasio`, `gaya`, teks clickbait ≤ 5 kata, subjek besar, kontras tinggi).

### 12.5 Prompt: Perkaya & Terjemahkan Prompt Gambar
```
Terjemahkan ke Bahasa Inggris dan perkaya menjadi prompt gambar satu paragraf.
Sisipkan: {character_lock_block}. Gaya: {visual_style.prompt_suffix}. Rasio: {aspect}.
Akhiri: "no text, no watermark, no logo".
```

### 12.6 Prompt: Rencana Adegan Motion
```
SYSTEM: Sutradara animasi gaya "{motion_style.name}". {motion_style.director_prompt}
Ubah naskah menjadi scene JSON sesuai skema v1 (terlampir). Aturan: tiap adegan 3–7 detik;
maks 2 aktor/adegan kecuali diperlukan; judul besar ≤ 6 kata; pakai HANYA preset latar/aset yang tersedia:
{preset_catalog}. Catatan pengguna: {director_note}.
```

---

## 13. Data Seeder (Realistis, Bahasa Indonesia)

> Lokasi: `database/seeders/`. Jalankan: `php artisan db:seed`. Teks di bawah adalah **contoh orisinal**; sesuaikan.

### 13.1 `NicheSeeder` (16 niche)
```php
$niches = [
 ['sejarah-peradaban','Sejarah & Peradaban','Dokumenter kerajaan, peradaban dunia, peristiwa besar, dan misteri masa lampau.','book-open','Populer',
   ['Kejayaan Armada Laut Majapahit','Runtuhnya Kota Pompeii dalam Sehari']],
 ['misteri-investigasi','Misteri & Investigasi','Kasus belum terpecahkan, arsip rahasia, dan fenomena aneh yang dikisahkan investigatif.','search','Tinggi Retensi',
   ['Hilangnya Penerbangan MH370: Apa yang Kita Tahu','Misteri Menara Kembar yang Tak Pernah Diumumkan']],
 ['horor-mistis','Cerita Horor & Mistis','Kisah seram malam hari, urban legend Nusantara, dan kejutan di akhir cerita.','moon','Viral',
   ['Penunggu Jembatan Tua di Kaki Gunung','Kos-kosan Angker di Yogyakarta']],
 ['kisah-islami','Kisah Islami & Hikmah','Sejarah peradaban Islam, keteladanan para sahabat, dan renungan penyejuk hati.','star',null,
   ['Perintah Iqra: Awal Peradaban Ilmu','Kisah Sahabat yang Menyentuh Hati']],
 ['sains-modern','Edukasi & Sains Modern','Antariksa, fisika, teknologi masa depan, dan fakta ilmiah yang dijelaskan sederhana.','flask-conical',null,
   ['Mengapa Langit Berwarna Biru','Bagaimana Lubang Hitam Terbentuk']],
 ['psikologi-selfdev','Psikologi & Pengembangan Diri','Kebiasaan sukses, psikologi perilaku, ketenangan batin, dan produktivitas.','lightbulb',null,
   ['Kenapa Kita Menunda Pekerjaan','5 Kebiasaan Pagi yang Mengubah Hidup']],
 ['bisnis-keuangan','Bisnis & Keuangan','Studi kasus merek dunia, strategi pemasaran, ekonomi global, dan kisah pengusaha.','trending-up','High RPM',
   ['Rahasia Bangkitnya Indomie ke Dunia','Mengapa Startup Unicorn Bisa Bangkrut']],
 ['kesehatan-gaya-hidup','Kesehatan & Gaya Hidup','Nutrisi, tidur berkualitas, kebugaran, dan edukasi kesehatan berbasis sains.','heart',null,
   ['Kenapa Kita Sering Terbangun Jam 3 Pagi','Manfaat Jalan Kaki 30 Menit']],
 ['berita-geopolitik','Berita & Geopolitik','Analisis kebijakan global, konflik antarnegara, ekonomi dunia, dan isu strategis.','globe','Trending',
   ['Mengapa Selat Malaka Begitu Strategis','Perebutan Laut Natuna dalam Peta Dunia']],
 ['biografi-tokoh','Biografi Tokoh Dunia','Perjalanan hidup, perjuangan, dan warisan tokoh paling berpengaruh.','user',null,
   ['B.J. Habibie: Dari Parepare ke Dunia Dirgantara','Perjalanan Hidup Nikola Tesla']],
 ['drama-dracin','Alur Drama & Drama Asia','Narasi drama emosional penuh intrik, romansa, dan pembalikan nasib.','film','High RPM',
   ['Istri yang Dibuang Kembali Sebagai Pemilik Perusahaan','Pewaris Tersembunyi di Kedai Kopi']],
 ['dongeng-anak','Dongeng & Animasi Anak','Fabel, petualangan imajinatif, dan edukasi ramah anak dengan pesan moral.','smile',null,
   ['Kancil dan Buaya yang Licik','Si Kura-Kura Pemberani']],
 ['budaya-nusantara','Budaya & Spiritual Nusantara','Kearifan lokal, mitologi Nusantara, filosofi Jawa, dan jejak leluhur Indonesia.','sparkles','Nusantara',
   ['Makna Filosofi Hanacaraka','Legenda Nyi Roro Kidul dan Pantai Selatan']],
 ['nilai-kehidupan','Edukasi & Nilai Kehidupan','Kisah penenang jiwa, refleksi kebijaksanaan, dan pelajaran moral lintas generasi.','sun',null,
   ['Pelajaran dari Seorang Tukang Becak','Rahasia Hidup Tenang di Tengah Kesibukan']],
 ['hewan-satwa','Hewan & Dunia Satwa','Perilaku kucing dan anjing, fakta unik satwa liar, serta kisah menyentuh tentang hewan.','paw-print',null,
   ['Kenapa Kucing Mengeong Pada Manusia','Kisah Setia Hachiko']],
 ['olahraga-epik','Olahraga & Momen Epik','Kisah comeback legendaris, analisis taktik sepak bola, dan perjuangan atlet dunia.','trophy',null,
   ['Comeback Terbesar dalam Sejarah Liga Champions','Perjalanan Timnas Garuda ke Piala Asia']],
];
foreach ($niches as $i => [$slug,$name,$desc,$icon,$badge,$examples]) {
  Niche::updateOrCreate(['slug'=>$slug],[
    'name'=>$name,'description'=>$desc,'icon'=>$icon,'badge'=>$badge,'sort'=>$i+1,'is_active'=>true,
    'example_topics'=>$examples,'system_prompt'=>config("studio.niche_prompts.$slug",''),
  ]);
}
```

### 13.2 `MotionStyleSeeder` (7 gaya)
```php
$styles = [
 ['kartun-flat','Kartun Flat','Ilustrasi pastel bergaris tepi','Tokoh kartun dan benda hidup memerankan isi naskah; ramah untuk semua topik.','flat'],
 ['whiteboard-sketch','Whiteboard Sketch','Papan kapur/putih digambar tangan','Gambar arsiran dimunculkan satu per satu, kata kunci berwarna; cocok edukasi, sejarah, kesehatan.','whiteboard'],
 ['stickman','Stickman','Komik harian, judul besar','Tokoh lidi berekspresi datar yang lucu dengan latar keseharian dan judul pemancing; cocok komedi, motivasi, keuangan.','stickman'],
 ['stickman-purba','Stickman Manusia Purba','Zaman batu: gua, api, mamut','Stickman berpakaian kulit hewan dengan gua, api unggun, dan mamut; lucu untuk sejarah & "zaman dulu vs sekarang".','stickman_prehistoric'],
 ['paper-cut','Paper Cut','Kolase potongan kertas berlapis','Semua tampak seperti potongan karton berlapis dengan bayangan dan gerak stop-motion; cocok dongeng & dokumenter.','papercut'],
 ['peta-sejarah','Peta Sejarah','Peta kuno, rute, wilayah meluas','Kamera terbang di atas peta perkamen, wilayah menyala, rute pasukan/kapal, pita tahun.','map'],
 ['kinetic-typography','Kinetic Typography','Kata-kata bergerak mengikuti suara','Teks besar muncul kata demi kata sesuai suara; kata kunci beda font, warna, garis bawah.','kinetic'],
];
```

### 13.3 `VisualStyleSeeder` (16 gaya) — `slug | nama | prompt_suffix`
| slug | Nama | `prompt_suffix` (Bahasa Inggris) |
|---|---|---|
| sinematik-realistis | Sinematik Realistis | `documentary cinematic photograph, 35mm film look, dramatic lighting, sharp realistic detail, wide cinematic composition` |
| stickman-putih | Stickman Putih (2D) | `flat 2D illustration, white-headed stickman characters, minimal clean background, simple shapes` |
| stickman-purba | Stickman Manusia Purba | `cave wall painting style, stickman figures and ochre handprints, prehistoric textures, earthy palette` |
| sketsa-pensil | Sketsa Tangan (Pensil & Arang) | `hand-drawn graphite and charcoal sketch on textured paper, cross-hatching` |
| anime-2d | Anime Jepang 2D | `Japanese anime 2D, crisp cel shading, painted cinematic backgrounds` |
| animasi-3d | Animasi 3D Stylized | `stylized 3D CGI animation, soft global illumination, expressive characters, family-film look` |
| clay-3d | Clay 3D / Plastisin | `claymation diorama, handmade plasticine textures, stop-motion feel, fingerprint details` |
| kolase-kertas | Kolase & Potongan Kertas | `layered papercraft shadowbox, cut paper depth, soft drop shadows` |
| komik-webtoon | Komik / Webtoon | `digital comic webtoon, bold ink lines, vivid colors, dramatic lighting` |
| lukisan-minyak | Lukisan Cat Minyak | `classic oil painting on canvas, thick impasto brushstrokes, museum lighting` |
| cat-air-dongeng | Cat Air Buku Dongeng | `soft watercolor storybook illustration, pastel gradients, delicate ink outlines` |
| flat-vector | Flat Vector Infografis | `modern flat vector infographic style, clean shapes, limited palette, explainer look` |
| horor-gelap | Horor Gelap & Misteri | `dark moody cinematic horror, heavy fog, chiaroscuro, eerie atmosphere` |
| arsip-vintage | Arsip Film Vintage | `vintage archival film photograph, organic grain, sepia and dusty tones` |
| pixel-art | Pixel Art Retro 16-Bit | `retro 16-bit pixel art, limited palette, game-scene composition` |
| futuristik-neon | Futuristik Sci-Fi Neon | `futuristic sci-fi cinematic, cyan and magenta neon lighting, high-tech aesthetic` |
> `thumbnail_suffix` default = `prompt_suffix + ", bold composition, high contrast, large subject, space for headline"`.

### 13.4 `VoiceSeeder` (30 suara)
Nama persona di bawah memetakan ke `provider_voice` (nama suara prebuilt Gemini TTS). **Verifikasi daftar suara & gender terbaru di dokumentasi Gemini sebelum seed; kolom gender wajib disesuaikan.**
```php
// [slug, display_name, persona, category, gender, provider_voice, style_prompt]
$voices = [
 // Wanita (15)
 ['ani','Ani','Ceria & Lincah','Gaya Hidup & Kuliner','female','Zephyr','cheerful, vibrant, bubbly, enthusiastic modern lifestyle host'],
 ['nadia','Nadia','Hangat & Empatik','Storytelling & Inspirasi','female','Kore','warm, empathetic, gentle storyteller'],
 ['ayu','Ayu','Tenang & Elegan','Kesehatan & Biografi','female','Leda','calm, elegant, reassuring'],
 ['sinta','Sinta','Cerdas & Terstruktur','Edukasi & Sains','female','Aoede','clear, intelligent, structured explainer'],
 ['laras','Laras','Halus & Dongeng','Dongeng & Anak','female','Callirrhoe','soft, fairy-tale narrator, playful pauses'],
 ['rani','Rani','Tegas & Profesional','Bisnis & Analisis','female','Autonoe','firm, professional, confident analyst'],
 ['dina','Dina','Cepat & Antusias','Shorts, Reels & TikTok','female','Despina','fast-paced, energetic, punchy'],
 ['maya','Maya','Intrik & Misteri','Misteri & True Crime','female','Erinome','low, suspenseful, investigative'],
 ['putri','Putri','Lembut & Syahdu','Kisah Islami & Motivasi','female','Laomedeia','gentle, serene, reflective'],
 ['citra','Citra','Segar & Ramah','Wisata & Budaya','female','Achernar','fresh, friendly, travel host'],
 ['tari','Tari','Emosional & Menyentuh','Drama & Kisah Nyata','female','Gacrux','emotional, heartfelt, dramatic'],
 ['wulan','Wulan','Dokumenter Klasik','Sejarah & Dokumenter','female','Pulcherrima','classic documentary narration, measured pace'],
 ['intan','Intan','Elegan & Modern','Kecantikan & Fashion','female','Vindemiatrix','elegant, modern, polished'],
 ['nisa','Nisa','Ramah & Informatif','Kesehatan & Parenting','female','Sulafat','friendly, informative, caring'],
 ['sari','Sari','Kritis & Menarik','Review & Fakta Unik','female','Sadachbia','curious, critical, engaging'],
 // Pria (15)
 ['bima','Bima','Berwibawa & Dalam','Dokumenter & Sejarah','male','Charon','deep, authoritative documentary voice'],
 ['raka','Raka','Dramatis & Bertenaga','Storytelling Epik','male','Fenrir','dramatic, powerful, epic trailer feel'],
 ['dimas','Dimas','Santai & Modern','Edukasi & YouTube','male','Puck','casual, upbeat, modern youtuber'],
 ['arif','Arif','Bijaksana & Teduh','Islami & Refleksi','male','Orus','wise, soothing, contemplative'],
 ['surya','Surya','Gelap & Misterius','Horor & Misteri','male','Umbriel','dark, slow, mysterious whisper'],
 ['fajar','Fajar','Jelas & Profesional','Berita & Finansial','male','Algieba','clear, neutral news anchor'],
 ['bagas','Bagas','Investigatif & Tajam','Fakta & Investigasi','male','Algenib','sharp, investigative, direct'],
 ['rehan','Rehan','Enerjik & Viral','Shorts & TikTok','male','Enceladus','high-energy, viral short-form'],
 ['hendra','Hendra','Mentor Bisnis','Bisnis & Pengembangan Diri','male','Iapetus','mentor-like, confident, motivating'],
 ['galih','Galih','Futuristik & Cerdas','Teknologi & Sains','male','Rasalgethi','smart, futuristic, precise'],
 ['tama','Tama','Petualang & Hangat','Alam & Petualangan','male','Alnilam','adventurous, warm, outdoorsy'],
 ['satria','Satria','Tegas & Patriotik','Militer & Biografi','male','Schedar','firm, patriotic, disciplined'],
 ['yoga','Yoga','Kalem & Podcast','Podcast & Obrolan','male','Achird','relaxed conversational podcast host'],
 ['bayu','Bayu','Komentator Seru','Olahraga & Fakta Seru','male','Zubenelgenubi','lively sports commentator'],
 ['ilham','Ilham','Puitis & Mendalam','Kisah Hidup & Drama','male','Sadaltager','poetic, deep, introspective'],
];
```
Suara Motion (8 suara cepat) = subset: Kore, Aoede, Leda, Zephyr, Charon, Orus, Puck (default, ditandai *disarankan*), Fenrir.

### 13.5 `SubtitleStyleSeeder` (15 gaya)
`slug | nama | badge | deskripsi`
1. `klasik-emas` Klasik Emas Sinematik (Populer) — kapsul gelap navy, bingkai emas, huruf kuning emas
2. `dokumenter-film` Dokumenter Film (Film/Docu) — teks kuning tanpa kotak, bayangan hitam
3. `viral-bold` Viral Bold (Shorts/Reels) — huruf tebal putih, kata aktif hijau neon/kuning
4. `kapsul-putih` Kapsul Putih (TikTok/IG) — kapsul putih, teks hitam
5. `karaoke-cyan` Karaoke Cyan (Musik/Cerita) — kapsul gelap, kata berjalan cyan
6. `studio-clean` Studio Clean (YouTube HD) — kotak hitam semi-transparan, teks putih
7. `berita-investigasi` Berita & Investigasi — bar dengan aksen merah-emas di kiri
8. `komik-pop` Komik Pop (Seru/Anak) — kuning cerah, outline merah & hitam
9. `cyber-magenta` Cyberpunk Magenta (Sci-Fi) — kapsul ungu gelap, pendar neon pink
10. `serif-royal` Serif Royal (Sejarah/Kisah) — serif elegan putih gading, bingkai emas tipis
11. `retro-terminal` Retro Terminal (Misteri/Arsip) — monospace hijau-amber
12. `horor-merah` Horor Merah (Horor/Misteri) — teks merah darah, latar gelap
13. `zamrud-islami` Zamrud Islami & Alam (Religi/Alam) — kapsul hijau zamrud, bingkai emas halus
14. `pastel-story` Pastel Story (Lifestyle/Vlog) — kapsul krem-pastel
15. `minimal-putih` Minimalis Putih (Bersih) — teks putih dengan outline hitam halus

### 13.6 Efek, filter, bahasa, BGM
```php
$camera  = ['zoom_in'=>'Zoom In','zoom_out'=>'Zoom Out','pan_left'=>'Pan Kiri','pan_right'=>'Pan Kanan',
            'tilt_up'=>'Tilt Atas','tilt_up_fast'=>'Tilt Atas (Cepat)','tilt_down'=>'Tilt Bawah','static'=>'Diam'];
$overlay = ['none'=>'Tanpa Overlay','dust_bokeh'=>'Partikel Debu & Bokeh','light_flare'=>'Kilau Cahaya / Flare',
            'rain_embers'=>'Rintik Hujan & Bara','snow'=>'Salju','fireflies'=>'Kunang-kunang'];
$filters = ['cinematic_contrast'=>'Sinematik Kontras Tinggi','warm_gold'=>'Hangat Keemasan','cool_teal'=>'Dingin Teal',
            'vintage_sepia'=>'Vintage Sepia','mono_noir'=>'Hitam Putih Noir','natural'=>'Natural (Tanpa Filter)'];
$languages = [['id','Bahasa Indonesia','Bahasa Indonesia','id-ID'],['en','English','English','en-US'],['ms','Malay','Bahasa Melayu','ms-MY'],
  ['ar','Arabic','العربية','ar-XA'],['es','Spanish','Español','es-ES'],['ja','Japanese','日本語','ja-JP'],['zh','Chinese','中文','cmn-CN'],
  ['ko','Korean','한국어','ko-KR'],['fr','French','Français','fr-FR'],['de','German','Deutsch','de-DE'],['ru','Russian','Русский','ru-RU'],
  ['pt','Portuguese','Português','pt-BR'],['th','Thai','ภาษาไทย','th-TH'],['hi','Hindi','हिन्दी','hi-IN'],['tr','Turkish','Türkçe','tr-TR']];
```
BGM: siapkan **minimal 12 trek berlisensi** (CC0/berlisensi komersial) dengan `mood` (epik-sejarah, misteri, tenang-religi, ceria, dramatis, sains-futuristik, horor, motivasi, lofi, cerita-anak, berita, petualangan). **Jangan memakai musik berhak cipta tanpa lisensi.** Auto-Match: pilih trek acak dari `niche_slugs` yang cocok.

### 13.7 `AiModelSeeder` & `CreditPackageSeeder`
```php
// kind=video (Image-to-Video 5 detik) — harga kredit default, edit sesuai biaya provider aktual
['bytedance-v1-pro-fast','ByteDance V1 Pro Fast','Render cepat 5 dtk',16],
['grok-imagine','Grok Imagine','Mulus & tajam',18],
['minimax-h3','MiniMax H3','Resolusi 768p',20],
['pixverse-v6','Pixverse V6','Sinema HD',29],
['minimax-hailuo','MiniMax Hailuo','Ultra sinematik',56],
['kling-2-6-pro','Kling 2.6 Pro','Karakter hidup',56],
// kind=image: 'z-image-pro' (1 kredit), 'flux-1-schnell-cf' (0)
// kind=text: default Gemini Flash terbaru; kind=tts: Gemini TTS terbaru
```
```php
CreditPackage::insert([
 ['slug'=>'starter','name'=>'Paket Starter','credits'=>250,'price_idr'=>44000,'badge'=>null],
 ['slug'=>'kreator','name'=>'Paket Kreator','credits'=>500,'price_idr'=>88000,'badge'=>'Populer'],
 ['slug'=>'studio-pro','name'=>'Paket Studio Pro','credits'=>1000,'price_idr'=>176000,'badge'=>'Channel Aktif'],
 ['slug'=>'agensi','name'=>'Paket Agensi','credits'=>2500,'price_idr'=>440000,'badge'=>'Produksi Massal'],
]);
```
Harga/kredit default Rp176 **[ASUMSI — tentukan sendiri berdasarkan margin biaya Kie.ai]**. Hitung margin: `harga_per_kredit − biaya_provider_per_kredit ≥ 30%`.

### 13.8 `DemoSeeder` (hanya `APP_ENV=local`)
```php
$users = [
 ['Rina Wulandari','rina.wulandari@contoh.test'],['Dedi Kurniawan','dedi.kurniawan@contoh.test'],
 ['Siti Nurhaliza Putri','siti.putri@contoh.test'],['Budi Santoso','budi.santoso@contoh.test'],
 ['Agus Prasetyo','agus.prasetyo@contoh.test'],['Studio Nusantara Media','admin@nusantaramedia.test'],
];
// tiap user: credit_balance acak 4–500; 1–3 proyek (judul: "Kejayaan Armada Laut Majapahit",
// "Misteri Hilangnya Kota Pompeii", "Kisah Sahabat Bilal bin Rabah", "Kenapa Gaji Habis di Tengah Bulan", ...)
// proyek video: 8–16 adegan × 4 shot dengan prompt Indonesia realistis; status campuran empty/ready/failed
// order top-up: 2–4 per user, status campuran paid/pending/expired, nominal sesuai paket
Admin::create(['name'=>'Admin Sinema','email'=>'admin@sinemastudio.test','role'=>'admin']);
```

---

## 14. Keamanan, Privasi, Kepatuhan

| Area | Kontrol |
|---|---|
| Secret | API key pengguna dienkripsi (`Crypt`); tidak pernah dikirim ke klien; log dimasking (`AIza…XVwg`) |
| Autorisasi | Policy per model (`ProjectPolicy`, `AssetPolicy`); semua kueri discope `user_id` |
| Rate limit | Login 10/mnt/IP; API 120/mnt/user; generate 30/mnt/user; top-up 5/jam |
| Upload | Whitelist MIME, batas ukuran (gambar 10 MB, audio 20 MB, klip 100 MB), scan ekstensi ganda, nama file diacak, proses ulang gambar (strip EXIF) |
| Webhook | Verifikasi signature Midtrans (SHA512 `order_id+status+gross+serverKey`), idempoten per `gateway_ref` |
| Kredit | Semua mutasi dalam transaksi + `FOR UPDATE`; ledger append-only; rekonsiliasi harian `users.credit_balance == SUM(ledger)` |
| CSRF/XSS | Inertia CSRF default, escape output, CSP ketat; render subtitle/JSON Motion hanya dari skema tervalidasi |
| Privasi | Kebijakan Privasi, hapus akun (anonimisasi + hapus aset ≤ 30 hari), ekspor data |
| Moderasi | Filter kata terlarang pada topik/naskah; log penolakan; tombol laporkan; blokir pengguna |
| Hak cipta | Ketentuan: pengguna menjamin hak atas materi unggahan; BGM bawaan berlisensi; hindari prompt tokoh/merek berhak cipta |
| Backup | pg_dump harian (retensi 14 hari) + snapshot storage mingguan |

---

## 15. Non-Functional Requirements

| Kategori | Target |
|---|---|
| Kinerja halaman | LCP < 2,5 dtk di 4G; bundle awal < 250 KB gz (lazy-load render engine & renderer Motion) |
| Ketersediaan | 99,5% bulanan (kecuali pemeliharaan terjadwal) |
| Skalabilitas awal | 2.000 pengguna aktif/bulan, 200 batch generate paralel |
| Observabilitas | Metrik per provider (latensi, error rate, 429), alert Slack/Telegram/WhatsApp admin |
| Aksesibilitas | Kontras AA, fokus keyboard, label ARIA pada kontrol utama |
| i18n | Semua string melalui `vue-i18n`; default `id` |
| Kompatibilitas | Android Chrome 110+, iOS Safari 17+, Chrome/Edge/Firefox desktop terbaru |

---

## 16. Struktur Proyek & Konfigurasi

```
app/
  Http/Controllers/{Auth,Project,Scene,Shot,Batch,Key,Credit,Topup,Render,Admin}/
  Services/{Studio,Credits,Keys,Batch,Render,Motion,Seo}/
  Providers/Ai/{GeminiProvider,CloudflareImageProvider,KieImageProvider,KieVideoProvider}.php
  Jobs/{GenerateAnglesJob,GenerateScriptJob,GenerateTtsJob,GenerateImageJob,GenerateVideoJob,PollVideoJob,MotionPlanJob}.php
  Models/ Policies/ Events/ Console/Commands/{ProviderBalance,ReconcileCredits,PurgeDeleted}.php
config/studio.php
database/{migrations,seeders,factories}
resources/js/
  Pages/{Dashboard,Project/Storyboard,Project/Merger,Motion/Studio,Projects,Admin/*}.vue
  Components/{NicheGrid,AngleCard,SceneCard,ShotCard,CharacterLock,VoicePicker,StylePicker,BatchPanel,KeyModal,TopupModal}.vue
  render/{engine.ts,timeline.ts,audioMix.ts,subtitles.ts,effects/*.ts,motion/{renderers/*.ts,schema.json}}
  stores/{auth,project,batch,credits}.ts
tests/{Feature,Unit}  resources/js/__tests__
```
`.env` penting:
```
APP_NAME="Sinema Studio"
DB_CONNECTION=pgsql
QUEUE_CONNECTION=redis
FILESYSTEM_DISK=s3
GOOGLE_CLIENT_ID= GOOGLE_CLIENT_SECRET= GOOGLE_REDIRECT_URI=
MIDTRANS_SERVER_KEY= MIDTRANS_CLIENT_KEY= MIDTRANS_IS_PRODUCTION=false
KIE_API_KEY= KIE_BASE_URL=
STUDIO_SIGNUP_CREDITS=4
STUDIO_FREE_RENDERS_PER_DAY=2
STUDIO_EXTRA_RENDER_COST=14
STUDIO_IMAGE_PRO_COST=1
STUDIO_MAX_KEYS_PER_PROVIDER=10
STUDIO_DEFAULT_GAP_SECONDS=10
```

---

## 17. Rencana Implementasi (Fase)

| Fase | Durasi* | Cakupan | Kriteria Selesai |
|---|---|---|---|
| **1 — Fondasi** | 2 minggu | Setup, auth Google, katalog + seeder, manajemen API key (uji koneksi, enkripsi, rotasi), kredit & ledger, dashboard + header, PWA dasar | Login → pasang key valid → saldo tampil; tes unit ledger & rotasi key hijau |
| **2 — Motion (MVP cepat)** | 3 minggu | Tab Motion: 2 gaya dulu (Stickman, Kartun Flat), naskah, TTS, scene JSON, pratinjau, render browser | Video Motion 1 menit ter-render di Android; JSON edit manual jalan |
| **3 — Video AI inti** | 4 minggu | Niche → angle → naskah 16 adegan → paket SEO → kunci karakter → generate massal (Cloudflare + TTS) → kartu adegan/shot | Batch 64 gambar + 16 VO selesai ≥ 90% tanpa intervensi |
| **4 — Penggabungan & Monetisasi** | 3 minggu | Studio Penggabungan lengkap, subtitle 15 gaya, BGM, render engine, kuota render, top-up Midtrans, riwayat | Render 10 menit 16:9 sukses; top-up otomatis menambah saldo |
| **5 — Premium & Polishing** | 3 minggu | Pro Image + Image-to-Video (Kie.ai), 5 gaya Motion sisanya, admin lengkap, FAQ, observabilitas, impor/ekspor proyek | Refund otomatis teruji; alert saldo provider aktif |
| **6 — Hardening** | 2 minggu | Uji beban, uji perangkat, keamanan (pentest ringan), dokumentasi, soft launch | Semua kriteria §18 lulus |
\*Estimasi untuk 1–2 developer fullstack; sesuaikan.

---

## 18. Kriteria Penerimaan & Pengujian

### 18.1 Uji fungsional wajib (Pest + Dusk/Playwright)
| ID | Skenario | Hasil yang diharapkan |
|---|---|---|
| T-01 | Login Google pengguna baru | Akun dibuat, saldo 4 kredit, ledger `signup` |
| T-02 | Simpan key Gemini tidak valid | Ditolak, pesan ramah, tidak tersimpan |
| T-03 | Simpan 11 key | Ditolak pada key ke-11 |
| T-04 | Generate angle tanpa key | Modal panduan key, tidak ada panggilan provider |
| T-05 | Angle sukses | 3 kartu valid skema; job `succeeded` |
| T-06 | Naskah 10 menit | 12–20 adegan, tiap adegan 4 shot, tanpa judul adegan duplikat |
| T-07 | Terapkan DNA dua kali | Blok `CHARACTER LOCK` tidak menumpuk |
| T-08 | Batch 80 item, key #1 kena 429 | Rotasi ke key lain; batch selesai; kegagalan tercatat |
| T-09 | Tutup tab di tengah batch | Job lanjut; progres sinkron saat dibuka kembali |
| T-10 | Gambar Pro dengan saldo 0 | Ditolak sebelum panggilan provider; modal Top-Up |
| T-11 | Image-to-Video gagal | Kredit dikembalikan (ledger `refund`) |
| T-12 | Klik Pro 2× cepat | Hanya 1 job & 1 potongan (idempotency) |
| T-13 | Render ke-1 & ke-2 hari ini | Gratis; ke-3 memotong 14 kredit; reset 00:00 WIB |
| T-14 | `render/complete` dengan token kedaluwarsa | Ditolak |
| T-15 | Webhook Midtrans duplikat | Saldo bertambah sekali |
| T-16 | Webhook signature salah | 403, tidak ada perubahan |
| T-17 | Impor JSON proyek berisi properti asing | Properti dibuang, proyek valid |
| T-18 | Pengguna A akses proyek pengguna B | 403/404 |
| T-19 | Rekonsiliasi harian | `balance == SUM(ledger)` untuk semua pengguna |
| T-20 | Render 10 menit di Android 4 GB RAM | Selesai atau gagal dengan pesan jelas + saran (turunkan rasio/hemat RAM), tanpa crash tab |

### 18.2 Definition of Done (per fitur)
Kode lulus Pint + PHPStan; tes unit/feature ada; string i18n; error state & empty state; log & metrik; migrasi reversibel; dokumentasi README/CHANGELOG diperbarui; diuji di Android Chrome & desktop.

---

## 19. Risiko & Mitigasi

| Risiko | Dampak | Mitigasi |
|---|---|---|
| Kuota/harga provider berubah | Biaya naik / fitur mati | Abstraksi provider, harga di DB, monitor saldo, ≥ 2 provider per jenis |
| Render browser gagal di HP lemah | Churn | Deteksi perangkat, mode hemat RAM, render per adegan, opsi render server berbayar |
| Pelanggaran hak cipta (musik/gambar/tokoh) | Hukum, strike YouTube | BGM berlisensi, ToS tegas, filter prompt, hindari tokoh/merek |
| Konten sensitif (Islami/kesehatan/berita) salah fakta | Reputasi | Guardrail prompt, disclaimer, laporan pengguna |
| Kunci API pengguna bocor | Kerugian pengguna | Enkripsi, masking, tidak dikirim ke klien, rotasi paksa bila anomali |
| Penyalahgunaan kredit gratis (akun massal) | Kerugian | Verifikasi Google, batas per IP/perangkat, deteksi pola |
| Output AI tidak konsisten (JSON rusak) | Gagal generate | Schema + retry + perbaikan otomatis + fallback model |
| Kemiripan dengan produk referensi | Sengketa | Nama, UI/UX, copy, ilustrasi, dan katalog dibuat sendiri; hanya fungsi yang setara |

---

## 20. Pertanyaan Terbuka (konfirmasi sebelum Fase 3)

1. Apakah **Garansi Render 14 kredit/proyek** menggantikan atau melengkapi kuota 2× gratis/hari? (BR-05)
2. Cloudflare: memakai **Workers AI REST langsung** atau **Worker kustom milik pengguna**? (F-15)
3. Apakah Image-to-Video juga boleh memakai **API key milik pengguna** (bukan hanya kredit platform)?
4. Apakah perlu **render server** untuk pengguna HP lemah di v1?
5. Provider pembayaran: **Midtrans (otomatis)** atau **Moota (mutasi bank)**? Rekomendasi: Midtrans.
6. Target bahasa narasi prioritas (selain Indonesia) untuk uji kualitas TTS?
7. Kebijakan retensi aset gratis (hapus otomatis setelah N hari?).

---

*Akhir dokumen.*
