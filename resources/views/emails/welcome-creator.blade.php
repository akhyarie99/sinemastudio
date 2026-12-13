<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Selamat Datang di Studio Produksi</title>
</head>
<body style="margin:0;padding:24px;background:#0f172a;font-family:Arial,Helvetica,sans-serif;color:#e2e8f0;">
    <div style="max-width:560px;margin:0 auto;background:#111827;border:1px solid #334155;border-radius:16px;padding:28px;">
        <h1 style="margin:0 0 12px;color:#fbbf24;font-size:22px;">Selamat Datang di Studio Produksi!</h1>
        <p style="margin:0 0 14px;line-height:1.6;">
            Halo <strong>{{ $user->name }}</strong>, akun kreator Anda telah berhasil aktif menggunakan Login Google (<strong>{{ $user->email }}</strong>).
        </p>
        <div style="background:#0f172a;border:1px solid #1e293b;border-radius:12px;padding:16px;margin:18px 0;">
            <p style="margin:0 0 6px;font-size:14px;color:#94a3b8;">Bonus Kredit Pendaftaran</p>
            <p style="margin:0;font-size:20px;font-weight:bold;color:#34d399;">{{ $user->credit_balance }} Kredit Gratis</p>
        </div>
        <p style="margin:0 0 18px;line-height:1.6;font-size:14px;color:#cbd5e1;">
            Mulai buat Video AI naratif maupun Konten Motion (Stickman, Kartun Flat, Whiteboard, Paper Cut, Kinetic Typography) langsung dari Dashboard Anda.
        </p>
        <a href="{{ url('/dashboard') }}" style="display:inline-block;background:#fbbf24;color:#0f172a;font-weight:bold;text-decoration:none;padding:12px 22px;border-radius:10px;font-size:14px;">
            Buka Dashboard Studio
        </a>
        <p style="margin:22px 0 0;font-size:12px;color:#64748b;">
            Email ini dikirim otomatis oleh Studio Produksi (studioproduksi.my.id).
        </p>
    </div>
</body>
</html>
