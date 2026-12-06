<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class OtpRegistrasiMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $nama,
        public string $kodeOtp,
        public int $menitBerlaku = 10,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Kode OTP Pendaftaran - C.A.F.E. E-Recruitment',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.otp-registrasi',
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
