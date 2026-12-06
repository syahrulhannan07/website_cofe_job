<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Kode OTP Pendaftaran</title>
    <style>
        body { font-family: 'Segoe UI', Arial, sans-serif; background: #f4ece9; margin: 0; padding: 0; }
        .container { max-width: 580px; margin: 32px auto; background: #fff; border-radius: 12px; overflow: hidden; box-shadow: 0 2px 12px rgba(75,46,43,0.08); }
        .header { background: #4B2E2B; padding: 32px; text-align: center; }
        .header h1 { color: #F3EDE6; font-size: 22px; margin: 0; letter-spacing: 0.5px; }
        .header p { color: #F7B750; font-size: 13px; margin: 6px 0 0; }
        .body { padding: 32px; }
        .greeting { font-size: 16px; color: #4B2E2B; font-weight: 600; margin-bottom: 12px; }
        .body p { font-size: 14px; color: #504440; line-height: 1.7; margin: 0 0 16px; }
        .otp-box { background: #F4ECE9; border: 1px solid #D5C4B3; border-radius: 12px; padding: 24px; margin: 20px 0; text-align: center; }
        .otp-code { font-size: 36px; font-weight: 800; letter-spacing: 10px; color: #4B2E2B; margin: 8px 0 0; font-family: 'Courier New', monospace; }
        .otp-label { font-size: 12px; color: #7A6555; margin: 0; text-transform: uppercase; letter-spacing: 1px; }
        .note { background: #FFF8F0; border-left: 4px solid #C69C6D; border-radius: 6px; padding: 12px 16px; margin: 16px 0; font-size: 13px; color: #6E625A; }
        .footer { background: #F4ECE9; padding: 20px 32px; text-align: center; font-size: 12px; color: #9E8A85; }
    </style>
</head>
<body>
<div class="container">
    <div class="header">
        <h1>C.A.F.E. E-Recruitment</h1>
        <p>Verifikasi Email Pendaftaran</p>
    </div>
    <div class="body">
        <p class="greeting">Halo, {{ $nama }}!</p>
        <p>Terima kasih telah mendaftar di C.A.F.E. Job. Gunakan kode OTP berikut untuk memverifikasi email Anda dan menyelesaikan pendaftaran:</p>

        <div class="otp-box">
            <p class="otp-label">Kode Verifikasi</p>
            <p class="otp-code">{{ $kodeOtp }}</p>
        </div>

        <div class="note">
            Kode ini berlaku selama <strong>{{ $menitBerlaku }} menit</strong>. Jangan bagikan kode ini kepada siapa pun, termasuk pihak yang mengaku dari C.A.F.E. Job.
        </div>

        <p>Jika Anda tidak merasa melakukan pendaftaran, abaikan email ini.</p>
    </div>
    <div class="footer">
        <p>Email ini dikirim secara otomatis oleh sistem C.A.F.E. E-Recruitment. Harap tidak membalas email ini.</p>
        <p>&copy; {{ date('Y') }} C.A.F.E. E-Recruitment. All rights reserved.</p>
    </div>
</div>
</body>
</html>
