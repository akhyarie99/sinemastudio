# PRD Fitur — Generator Musik AI untuk Sinema Studio

| | |
|---|---|
| **Versi** | 1.0 (draft) |
| **Tanggal** | 13 Desember 2026 |
| **Jenis dokumen** | PRD fitur tambahan (add-on) pada platform yang sudah berjalan |
| **Platform induk** | Sinema Studio (generate naskah, image, VO, editor musik, render MP4) |
| **Engine musik** | MuGen API v1 (`https://mugen.dinogreen.id/api/v1`) |
| **Stack** | Mengikuti Sinema Studio (asumsi: Laravel + Vue 3 + Inertia) |
| **Dokumen terkait** | `PRD_Platform_Musik_AI.md` (versi platform mandiri; dipakai sebagai referensi detail) |

> **Cara membaca dokumen ini:** karena Sinema Studio sudah punya akun user, pembayaran/kredit, notifikasi, dan editor, PRD ini **tidak membangun ulang** semuanya. Dokumen ini hanya mendefinisikan modul baru, titik sambungnya ke fitur yang ada, dan perubahan di editor/render. Bagian bertanda **[VERIFIKASI]** adalah asumsi yang harus dicocokkan dengan kode Sinema Studio sebelum implementasi.

---

## 1. Ringkasan

Pengguna Sinema Studio saat ini membuat video dengan alur **Naskah → Image → VO → Editor → Render MP4**, dan musik latar harus diunggah atau dipilih dari pustaka yang ada. Fitur ini menambahkan langkah **Musik AI**: user bisa membuat lagu atau musik latar (dengan vokal atau instrumental) langsung di dalam Sinema Studio, lalu memakainya di editor dan render MP4.

```
Naskah ─► Image ─► VO ─► [ MUSIK AI (baru) ] ─► Editor ─► Render MP4
                              │
                              └─ musik hasil generate otomatis masuk ke
                                 Media Library project dan track audio editor
```

**Nilai tambah:**
1. Musik latar yang cocok dengan naskah, tanpa perlu mencari atau mengunggah file.
2. Satu alur kerja tanpa pindah aplikasi (dari ide hingga MP4).
3. Sumber pendapatan baru: kredit musik atau kuota di paket membership.

---

## 2. Reuse vs Baru

| Kebutuhan | Di PRD mandiri | Di Sinema Studio |
|---|---|---|
| Registrasi/login/OTP | Dibangun baru | **Pakai yang ada** |
| Paket kredit / membership | Dibangun baru | **Pakai yang ada**, tambah satu jenis biaya `music_generate` **[VERIFIKASI: apakah sudah ada sistem kredit/kuota?]** |
| Pembayaran Midtrans | Dibangun baru | **Pakai yang ada**; hanya tambah paket/produk baru bila perlu **[VERIFIKASI]** |
| Notifikasi WhatsApp (Waresponder) | Dibangun baru | **Pakai yang ada**; hanya tambah event dan template baru **[VERIFIKASI]** |
| Media Library / aset project | – | **Pakai yang ada**; lagu disimpan sebagai aset bertipe audio |
| Editor musik + timeline | – | **Pakai yang ada**; tambah tombol "Gunakan di editor" dan fitur mixing (bagian 7) |
| Render MP4 (queue + FFmpeg) | – | **Pakai yang ada**; tambah aturan mixing musik + VO (bagian 7) |
| Panel admin | Dibangun baru | **Tambah menu** "Musik AI" di admin yang ada |
| **Klien MuGen + dispatcher antrean** | Baru | **Baru** (inti fitur ini) |
| **Form generate musik + library lagu** | Baru | **Baru** |
| **Moderasi input musik** | Baru | **Baru** (bisa memakai filter moderasi yang sudah ada bila ada) |
| **Musik dari naskah (auto prompt)** | – | **Baru** (diferensiasi utama) |

---

## 3. Tujuan & Indikator

| ID | Tujuan | Indikator |
|---|---|---|
| G1 | User menghasilkan musik latar dari dalam project tanpa meninggalkan Sinema Studio | ≥ 70% generate musik dilakukan dari halaman project |
| G2 | Musik hasil generate langsung terpakai di video | ≥ 50% lagu yang selesai dipakai di editor atau render |
| G3 | Tidak mengganggu fitur lama (render, VO, image) | Waktu render dan antrean render tidak naik secara berarti |
| G4 | Biaya terkendali | Modal per generate (MuGen) < 25% dari harga jual kredit |
| G5 | Akun MuGen aman | 0 pemblokiran akun karena konten user |

**Non-tujuan v1:** stem separation, remix, editor audio kompleks, vokal klon suara, publikasi otomatis ke YouTube, API publik untuk pihak ketiga.

---

## 4. Persona & Skenario

| Persona | Kebutuhan | Skenario |
|---|---|---|
| **Kreator video pendek** | Backsound cepat yang cocok dengan tema | Sudah punya naskah + VO, klik "Buat musik dari naskah", pilih satu dari 2 variasi, render |
| **Guru/pembuat konten edukasi** | Lagu tema atau jingle dengan lirik sendiri | Mode lirik: tulis lirik, pilih gaya, jadikan lagu pembuka video |
| **Pembuat video cerita/film pendek** | Musik instrumental per adegan | Generate beberapa instrumental dengan mood berbeda untuk adegan berbeda |

---

## 5. Requirement Fungsional

Prioritas: **P0** wajib MVP, **P1** sebaiknya di MVP, **P2** sesudahnya.

### 5.1 Generate musik
| ID | Requirement | Prioritas |
|---|---|---|
| FR-MUS-01 | Menu/tab **Musik AI** di dalam project Sinema Studio dan halaman mandiri "Musik Saya" | P0 |
| FR-MUS-02 | Mode **Prompt** (deskripsi ide), mode **Lirik** (lirik sendiri), dan toggle **Instrumental** | P0 |
| FR-MUS-03 | Validasi batas MuGen: `prompt` ≤ 2.000, `lyrics` ≤ 5.000, `styles` ≤ 1.900 karakter, `title` ≤ 100 | P0 |
| FR-MUS-04 | Preset gaya (mis. Cinematic, Lo-fi, Akustik Pop, Nasyid, Epic Orchestral) yang mengisi `styles`; daftar preset dikelola admin | P1 |
| FR-MUS-05 | Bantuan "Buat lirik dengan AI" via `/lyrics/generate` MuGen (tidak memotong kuota lagu), dibatasi per user per hari | P1 |
| FR-MUS-06 | Satu generate menghasilkan **2 variasi MP3**; user memilih atau memakai keduanya | P0 |
| FR-MUS-07 | Status tampil jelas: `queued` (dengan estimasi), `processing` (progress), `completed`, `failed`, `blocked` | P0 |
| FR-MUS-08 | Biaya dipotong saat submit, **dikembalikan otomatis** jika gagal/timeout/dibatalkan sebelum diproses | P0 |
| FR-MUS-09 | Batas aktif per user: maks. 3 generate musik `queued/processing` bersamaan (config) | P0 |
| FR-MUS-10 | Banner "Kapasitas musik sementara penuh" bila dispatcher dijeda (kuota MuGen habis, key bermasalah) | P0 |

### 5.2 Musik dari naskah (diferensiasi)
| ID | Requirement | Prioritas |
|---|---|---|
| FR-SCR-01 | Tombol **"Buat musik dari naskah"** di project: sistem membaca naskah yang sudah dibuat (fitur generate naskah yang ada) dan menyarankan `styles`, mood, dan `prompt` | P1 |
| FR-SCR-02 | User dapat mengedit saran sebelum generate (tidak otomatis memotong biaya) | P1 |
| FR-SCR-03 | Default untuk musik latar video ber-VO: **instrumental** aktif, agar vokal tidak bertabrakan dengan VO | P1 |
| FR-SCR-04 | Opsi per-adegan: saran musik berbeda untuk bagian naskah dengan mood berbeda (P2) | P2 |

*Catatan implementasi:* pembuatan saran `styles/prompt` memakai LLM/prompt yang sudah dipakai Sinema Studio untuk naskah (**[VERIFIKASI: layanan LLM yang dipakai]**). Biayanya dihitung terpisah dari kuota MuGen.

### 5.3 Library & integrasi aset
| ID | Requirement | Prioritas |
|---|---|---|
| FR-LIB-01 | Hasil generate otomatis tersimpan sebagai **aset audio** di Media Library project, berikut metadata (judul, durasi, gaya, sumber `mugen`) | P0 |
| FR-LIB-02 | Pemutar audio inline di halaman project dan library | P0 |
| FR-LIB-03 | Unduh MP3 oleh user (ber-otorisasi) | P0 |
| FR-LIB-04 | "Generate ulang dengan pengaturan sama" | P1 |
| FR-LIB-05 | Hapus/ganti judul lagu; aturan retensi file (default 90 hari, config) | P1 |
| FR-LIB-06 | Lagu dapat dipakai lintas project (library akun) | P1 |

### 5.4 Editor & render
| ID | Requirement | Prioritas |
|---|---|---|
| FR-EDT-01 | Tombol **"Gunakan di editor"** menaruh lagu ke track musik di timeline | P0 |
| FR-EDT-02 | Kontrol di track musik: volume, fade-in/out, trim awal-akhir | P0 |
| FR-EDT-03 | Jika durasi musik < durasi video: pilihan **loop dengan crossfade** atau berhenti dengan fade-out; jika lebih panjang: potong dengan fade-out | P0 |
| FR-EDT-04 | **Auto-ducking**: volume musik turun otomatis saat VO berbicara (toggle, default aktif) | P1 |
| FR-EDT-05 | Normalisasi loudness akhir render (target kira-kira −14 LUFS untuk konten online, config) | P1 |
| FR-EDT-06 | Render MP4 memakai file audio dari storage platform, bukan dari MuGen | P0 |

### 5.5 Notifikasi (memakai sistem WA/in-app yang ada)
| Event | Pesan | Prioritas |
|---|---|---|
| `music.completed` | "Musik "{{title}}" sudah jadi (2 variasi). Buka project: {{url}}" | P0 |
| `music.failed` | "Pembuatan musik gagal, biaya dikembalikan." | P0 |
| `admin.mugen_quota_low` / `admin.mugen_paused` | Alert kuota menipis atau dispatcher berhenti | P0 |

### 5.6 Admin
Menu **Musik AI** di admin Sinema Studio: status dispatcher (pause/resume), sisa kuota dan masa aktif paket MuGen, daftar generate dengan input lengkap, retry download, refund manual, blocklist moderasi, preset gaya, pengaturan `max_parallel`, biaya kredit per generate, laporan margin musik.

---

## 6. Model Biaya & Harga

**Definisi:** 1 generate = 1 task MuGen = memotong **2 kuota** MuGen = **2 variasi MP3**.

| Paket MuGen | Modal per generate |
|---|---|
| Custom 7 hari (Rp100/lagu) | **Rp200** (pilot, min. 1.000 lagu = Rp100.000) |
| Custom 14 / 21 / 30 hari | Rp250 / Rp290 / Rp320 |
| Spammer Suhu (Rp500.000 / 6.000 lagu) | Rp166 bila kuota harian terpakai penuh |
| Spammer Kultivasi (Rp800.000 / 12.000 lagu) | Rp132 bila kuota harian terpakai penuh |

Karena sudah di dalam platform yang ada, **tidak ada biaya checkout baru**; margin tidak lagi tergerus biaya tetap Midtrans untuk paket mini (selama memakai alur pembayaran Sinema Studio yang sama).

**Opsi penetapan harga (pilih salah satu atau gabungan):**
1. **Biaya kredit per generate** (mis. 1 generate musik = X kredit Sinema Studio). Harga jual referensi ±Rp1.000 per generate.
2. **Kuota termasuk di membership**: mis. paket tertentu mendapat N generate musik per bulan, tambahan dibeli per paket.
3. **Gratis terbatas**: 1 generate gratis per akun baru (kuota trial, dapat dimatikan).

Pengaturan di admin: `music_credit_cost`, `music_free_trial`, `mugen_cost_per_generate` (untuk laporan margin).

---

## 7. Integrasi dengan Editor & Render MP4

### 7.1 Alur data
```
Generate selesai ─► file MP3 diunduh ke storage platform
                 ─► baris `assets` (type=audio, source=mugen) dibuat di project
                 ─► muncul di Media Library + bisa ditarik ke track musik timeline
                 ─► render: baca file dari storage ► mix dengan VO ► mux ke video ► MP4
```

### 7.2 Aturan mixing (konsep FFmpeg)

Prinsip: VO selalu dominan, musik di belakang, loudness akhir seragam. **Contoh konsep di bawah harus diuji pada versi FFmpeg di server render.**

```bash
# input 0: video (tanpa audio / audio dibuang), input 1: VO, input 2: musik
# musik di-loop bila lebih pendek dari video, lalu dipotong sesuai durasi video
ffmpeg -i video.mp4 -i vo.mp3 -stream_loop -1 -i musik.mp3 \
  -filter_complex "
    [1:a]asplit=2[vo_sc][vo_mix];
    [2:a]volume=0.35,afade=t=in:st=0:d=1.5[bg];
    [bg][vo_sc]sidechaincompress=threshold=0.04:ratio=10:attack=15:release=350[bg_duck];
    [bg_duck][vo_mix]amix=inputs=2:duration=longest:dropout_transition=0,
      loudnorm=I=-14:TP=-1.5:LRA=11,
      afade=t=out:st=<DURASI_VIDEO-2>:d=2[aout]
  " \
  -map 0:v -map "[aout]" -c:v copy -c:a aac -b:a 192k -shortest output.mp4
```

Catatan:
- `-stream_loop -1` melooping input musik; durasi akhir dibatasi oleh `-shortest`/`-t`. Untuk loop mulus, pertimbangkan pra-proses crossfade ujung-ke-awal (job terpisah) bila ada sambungan yang terdengar.
- `sidechaincompress` melakukan ducking: musik turun saat VO aktif.
- Jika musik bervokal dipakai bersama VO, tampilkan peringatan "musik bervokal dapat bertabrakan dengan VO" dan sarankan instrumental.
- Parameter `volume`, ambang ducking, dan target LUFS dibuat **konfigurasi**, bukan hardcode.

### 7.3 Pemisahan beban kerja
Render FFmpeg berat CPU. **Jangan** menjalankan dispatcher MuGen di worker yang sama dengan render:
- Queue `music` (ringan, I/O) dengan worker terpisah.
- Daemon `mugen:dispatch` terpisah di Supervisor.
- Antrean render yang sudah ada tidak diubah.

---

## 8. Arsitektur Teknis (modul baru)

### 8.1 Komponen
```
Sinema Studio (Laravel + Vue/Inertia)
 ├─ [BARU] app/Domain/Music/
 │    ├─ MugenClient            (HTTP client + error mapping)
 │    ├─ MusicDispatcher        (daemon: submit + poll, maks. 2 paralel)
 │    ├─ Actions/CreateMusicGeneration, RefundMusicGeneration, SaveMusicAssets
 │    ├─ Jobs/DownloadMusicFiles, SyncMugenQuota
 │    └─ Moderation/MusicPromptFilter
 ├─ [ADAPTER] CreditGateway     → membungkus sistem kredit/kuota yang sudah ada
 ├─ [ADAPTER] NotificationGateway → membungkus WA/in-app yang sudah ada
 └─ [ADAPTER] AssetRepository   → menyimpan ke Media Library yang sudah ada
```

Tiga adapter memastikan modul musik tidak bergantung pada detail internal Sinema Studio; cukup implementasi interface-nya sesuai kode yang ada **[VERIFIKASI]**.

### 8.2 Dispatcher MuGen (ringkas)
Sama seperti PRD mandiri (bagian 8.3): platform tidak pernah mengirim > `MUGEN_MAX_PARALLEL` (2) task aktif; antrean ditahan di tabel milik Sinema Studio; menangani `429` (jeda), `400` kuota habis (pause + alert), `401/403` (pause + alert kritis), timeout 20 menit (refund). Polling tiap 8 detik; endpoint `/me` dipanggil tiap 5 menit untuk memantau sisa kuota dan masa aktif.

### 8.3 Pengunduhan hasil
Unduh `download_url` (butuh header auth) **oleh server**, simpan ke storage Sinema Studio, verifikasi `size`, retry 3×, **jangan** memakai `auto_delete=1` pada percobaan pertama. File di MuGen hilang setelah 2 hari, jadi unduh segera.

### 8.4 Keamanan
API key MuGen hanya di server (terenkripsi di settings/`.env`), tidak di frontend, tidak di log. File musik disajikan lewat controller ber-policy atau URL bertanda tangan (user hanya mengakses miliknya/project-nya).

---

## 9. Skema Database (tambahan)

Sesuaikan nama tabel/kolom dengan konvensi Sinema Studio **[VERIFIKASI]**.

### `music_generations`
`id`, `uuid`, `user_id`, `project_id` (nullable), `mode` (`prompt|lyrics`), `title`, `prompt`, `lyrics`, `styles`, `is_instrumental`, `source` (`manual|from_script`), `status` (`queued|submitted|processing|downloading|completed|failed|canceled|blocked`), `progress`, `mugen_task_id` (unique, nullable), `credit_cost`, `credit_ref` (referensi mutasi kredit, untuk refund idempoten), `submitted_at`, `completed_at`, `error_message`, `attempts`, `moderation_flags` (json), `ip`, `user_agent`, `created_at`, `updated_at`.
Index: `(status, created_at)`.

### `music_files` *(atau memakai tabel aset yang sudah ada dengan tipe `audio`)*
`id`, `music_generation_id`, `asset_id` (FK ke Media Library), `variant` (1/2), `mugen_file_id`, `storage_path`, `size_bytes`, `duration_seconds`, `downloaded_at`, `expires_at`.

### `music_style_presets`
`id`, `name`, `styles` (text), `is_instrumental_default`, `is_active`, `sort_order`.

### `music_blocklist_terms` *(atau menambah ke tabel moderasi yang sudah ada)*
`term`, `type` (`artist|title|keyword|regex`), `action` (`block|flag`), `is_active`.

### `settings` *(memakai tabel pengaturan yang ada)*
Key baru: `mugen_api_key` (encrypted), `mugen_max_parallel`, `mugen_paused`, `mugen_cost_per_generate`, `music_credit_cost`, `music_free_trial`, `music_max_active_per_user`, `music_file_retention_days`.

Aturan data: mutasi kredit untuk musik memakai referensi unik `(ref_type='music_generation', ref_id, type)` sehingga debit dan refund **idempoten**.

---

## 10. Moderasi, Hak Cipta & Kepatuhan

Karena seluruh generate berjalan lewat **satu akun MuGen** milik Sinema Studio, pelanggaran satu user dapat memengaruhi semua user. Dan karena musik masuk ke **video yang mungkin dipublikasikan**, risikonya lebih besar daripada musik yang hanya diunduh.

### 10.1 Izin dari MuGen
Owner MuGen mengonfirmasi lewat WhatsApp bahwa API boleh dipakai untuk app atau web sendiri. Simpan bukti, dan minta konfirmasi tertulis untuk dua hal berikut yang belum jelas:
1. Apakah hasil lagu boleh dipakai **komersial** (video yang dimonetisasi, dipasang iklan)?
2. Apakah ada keharusan atribusi atau batasan lain pada hasil lagu?

### 10.2 Moderasi input (sebelum kredit dipotong)
| Lapisan | Aturan | Tindakan |
|---|---|---|
| Panjang | Sesuai batas MuGen | Tolak |
| Nama artis/judul lagu populer di `prompt/styles/title` ("seperti lagu X", "style [artis]") | Blocklist + normalisasi | `blocked`, **tanpa potong kredit** |
| Kata terlarang (SARA, seksual eksplisit, kekerasan, penipuan) | Keyword + regex | `blocked` |
| Lirik hasil salin dari lagu lain | Heuristik/opsional (P2) | `flag` untuk review |
| Rate limit | Maks. aktif per user + maks. per hari | Tolak sementara |

Pada alur **musik dari naskah**, saran prompt yang dibuat LLM juga **harus melewati filter yang sama** sebelum dikirim.

### 10.3 Jejak audit
Setiap generate menyimpan `user_id`, project, input lengkap, IP, waktu, hasil moderasi. Tersedia tombol **Laporkan** dan prosedur takedown; admin bisa menghapus konten dan menangguhkan user.

### 10.4 Pembaruan ToS Sinema Studio (poin tambahan)
- User bertanggung jawab atas prompt/lirik dan penggunaan hasil musik, termasuk klaim hak cipta.
- Larangan meniru lagu/artis tertentu dan konten terlarang.
- Hasil musik dibuat AI; tidak ada jaminan bebas klaim pihak ketiga, termasuk sistem pengenalan konten otomatis di platform video.
- Hak penggunaan komersial mengikuti jawaban butir 10.1.
- Platform berhak menolak, menghapus, dan menangguhkan akun; kredit tidak dikembalikan untuk pelanggaran.
- Pertimbangkan review hukum untuk teks ToS final.

---

## 11. Requirement Non-Fungsional

| Area | Requirement |
|---|---|
| **Keamanan** | API key terenkripsi; file ber-policy; rate limit pada endpoint generate dan lirik AI; validasi input server-side |
| **Integritas** | Debit/refund kredit dalam DB transaction + lock; idempoten; saldo tidak boleh negatif |
| **Kinerja** | Submit generate < 500 ms (tidak menunggu MuGen); polling ringan; tidak menambah beban pada render |
| **Keandalan** | Dispatcher dijaga Supervisor; job retry dengan backoff; tugas yatim (stuck) dibersihkan oleh watchdog |
| **Observabilitas** | Log terstruktur tanpa data sensitif, metrik: durasi render rata-rata, rasio gagal, panjang antrean, sisa kuota MuGen |
| **Kapasitas** | Throughput dibatasi MuGen (2 paralel); UI memberi estimasi tunggu jujur; kapasitas naik lewat paket MuGen lebih besar |
| **Kompatibilitas** | Tidak mengubah perilaku fitur lama (naskah, image, VO, render) bila fitur musik dimatikan (feature flag `music_ai_enabled`) |

---

## 12. Rollout & Roadmap

### 12.1 Feature flag & pilot
- Feature flag `music_ai_enabled` per environment; awalnya aktif hanya untuk akun internal/undangan.
- **Pilot:** beli paket Custom 1.000 lagu / 7 hari (±Rp100.000, = 500 generate). Ukur durasi render per generate, rasio gagal, pemakaian di editor, dan tanggapan user. Pindah ke paket Suhu/Kultivasi hanya bila pemakaian harian stabil.

### 12.2 Urutan implementasi (file instruksi untuk Claude Code)
| File | Isi |
|---|---|
| `fitur_musik01_mugen_client.md` | `MugenClient`, pengaturan key, sinkron kuota `/me`, health check, feature flag |
| `fitur_musik02_skema_kredit.md` | Tabel baru, `CreditGateway` (debit/refund idempoten), pengaturan biaya |
| `fitur_musik03_generate_dispatcher.md` | Form generate (3 mode), moderasi dasar, antrean, dispatcher + poller, unduh file |
| `fitur_musik04_library_aset.md` | Simpan ke Media Library, pemutar, unduh ber-policy, retensi |
| `fitur_musik05_editor_render.md` | "Gunakan di editor", fade/trim/loop, ducking, loudnorm, uji render |
| `fitur_musik06_musik_dari_naskah.md` | Saran `styles/prompt` dari naskah, filter moderasi, preset gaya |
| `fitur_musik07_notifikasi_admin.md` | Event WA/in-app, menu admin Musik AI, alert kuota, laporan margin |
| `fitur_musik08_moderasi_legal.md` | Blocklist, laporan, update ToS, uji menyeluruh, rilis bertahap |

### 12.3 Estimasi urutan prioritas
`01 → 02 → 03 → 04 → 05` adalah inti MVP (musik bisa dibuat dan dipakai di render). `06` (musik dari naskah) adalah nilai jual utama, sebaiknya menyusul sesudah inti stabil. `07–08` wajib selesai sebelum dibuka ke publik.

---

## 13. Pengujian & Penerimaan

**Test otomatis (dengan `Http::fake()` untuk MuGen):**
- Dispatcher tidak pernah mengirim > 2 task aktif; menangani `429`, `400 kuota`, `401/403`, timeout.
- Debit hanya sekali; refund hanya sekali; input `blocked` tidak memotong kredit.
- Download: ukuran tidak cocok → retry; user A tidak bisa mengakses file user B.
- Feature flag mati → menu musik tidak muncul, render lama tidak berubah.

**Kriteria penerimaan (UAT):**
1. Dari project, user membuat musik instrumental → status berjalan → selesai → muncul di Media Library.
2. Lagu ditarik ke timeline, dengan VO aktif; render MP4 menghasilkan VO jelas dengan musik di belakang (ducking terdengar).
3. Video 60 detik dengan musik 30 detik: loop atau fade-out bekerja sesuai pilihan, tanpa klik/pop di sambungan.
4. Generate gagal (simulasi) → kredit kembali, user diberi tahu.
5. Key MuGen dicabut (simulasi) → dispatcher berhenti, admin menerima alert, user melihat banner.
6. Render video tanpa musik AI tetap berjalan sama seperti sebelumnya.

---

## 14. Risiko & Mitigasi

| Risiko | Mitigasi |
|---|---|
| Satu akun MuGen untuk semua user; konten bermasalah bisa memblokir akun | Moderasi berlapis, log audit, suspend cepat, ToS, izin tertulis |
| Klaim hak cipta/Content ID pada video yang memakai musik AI | ToS, informasi jelas ke user, konfirmasi hak komersial ke MuGen |
| Throughput terbatas (2 paralel) | Estimasi tunggu jujur, batas aktif per user, banner kapasitas, naik paket bila perlu |
| Kuota harian MuGen hangus (Suhu/Kultivasi) | Pilot di Custom; pindah hanya bila permintaan harian stabil |
| Render dan dispatcher berebut resource | Queue + worker + daemon terpisah |
| File di MuGen hilang setelah 2 hari | Unduh segera, retry, alert `download_failed` |
| Ketergantungan engine pihak ketiga | Interface `MusicEngine` agar engine bisa diganti; komunikasi rutin dengan owner MuGen |
| Musik bervokal bertabrakan dengan VO | Default instrumental untuk video ber-VO, ducking, peringatan di UI |
| Asumsi tentang Sinema Studio keliru | Daftar **[VERIFIKASI]** dicek di awal; adapter menyerap perbedaan |

---

## 15. Daftar [VERIFIKASI] Sebelum Coding

1. Apakah Sinema Studio sudah punya sistem **kredit/kuota/membership**? Jika belum, ambil bagian 5.2–5.3 dan 11 dari `PRD_Platform_Musik_AI.md`.
2. Apakah **Midtrans** dan **notifikasi WA (Waresponder)** sudah terpasang? Jika belum, gunakan bagian 9 dan 10 dari PRD mandiri.
3. Struktur **Media Library/aset project** (nama tabel, tipe audio, relasi ke timeline).
4. Cara editor menyimpan **timeline** (JSON?) dan cara render membaca track audio.
5. Mesin render: FFmpeg langsung atau lewat library; versi FFmpeg di server render.
6. Layanan **LLM** yang dipakai untuk naskah (untuk fitur musik dari naskah).
7. Storage file (lokal atau S3-compatible) dan kebijakan retensi yang berlaku.
8. Sistem **queue/Supervisor** yang dipakai (Redis? database?) dan kapasitas server.
9. Apakah sudah ada **moderasi** konten untuk prompt/naskah yang bisa dipakai ulang.

---

## 16. Open Questions

| # | Pertanyaan | Dampak |
|---|---|---|
| 1 | Hasil musik boleh dipakai komersial oleh end user? (konfirmasi ke MuGen) | ToS dan promosi fitur |
| 2 | Harga: biaya kredit per generate, kuota di membership, atau keduanya? | Margin dan paket |
| 3 | Nama menu: "Musik AI", "Music Studio", atau lainnya? | UI dan branding |
| 4 | Trial gratis untuk fitur musik? Berapa? | Biaya akuisisi |
| 5 | Lagu berlaku lintas project (library akun) atau per project? | Skema data dan UX |
| 6 | Perlu preset musik per jenis video (cerita, edukasi, iklan, religi)? | Preset dan konversi |
| 7 | Retensi file lagu yang diinginkan (30/90/180 hari)? | Biaya storage |

---

## Lampiran A — Payload MuGen

```json
// Prompt + vokal
{ "mode": "prompt", "prompt": "Musik latar hangat untuk video cerita keluarga",
  "styles": "Acoustic Pop, Warm Guitar", "title": "Hangat Pagi", "is_instrumental": false }

// Lirik sendiri
{ "mode": "lyrics", "title": "Tema Kelas", "styles": "Upbeat Pop, Female Vocal",
  "lyrics": "[Verse 1]\n...\n[Chorus]\n...", "is_instrumental": false }

// Instrumental untuk backsound ber-VO
{ "mode": "prompt", "prompt": "Backsound cinematic lembut untuk narasi",
  "styles": "Cinematic Ambient, Soft Piano, Strings", "title": "Narasi Tenang",
  "is_instrumental": true }
```

## Lampiran B — Siklus Status

```
queued ─► submitted ─► processing ─► downloading ─► completed
  │            └──────────┴─────────────┴──────────► failed (refund)
  └─► canceled (refund)         blocked (ditolak moderasi, tanpa debit)
```

## Lampiran C — Checklist Go-Live

- [ ] Feature flag `music_ai_enabled` bekerja; mati = sistem lama utuh
- [ ] Paket MuGen pilot aktif; API key tersimpan terenkripsi
- [ ] Dispatcher di Supervisor terpisah dari worker render
- [ ] Alert kuota MuGen dan dispatcher `paused` teruji
- [ ] Ducking dan loudnorm teruji pada beberapa jenis video
- [ ] ToS terbarui; bukti izin MuGen tersimpan
- [ ] Blocklist awal terisi; tombol laporan aktif
- [ ] Laporan margin musik tampil di admin
