<?php

namespace App\Services;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class EmailSender
{
    public const RESULT_SENT = 'sent';
    public const RESULT_DEFERRED = 'deferred';
    public const RESULT_FAILED = 'failed';

    public const PRIORITY_CRITICAL = 'critical';
    public const PRIORITY_NORMAL = 'normal';

    private const PLACEHOLDER_ADDRESSES = [
        '',
        'hello@example.com',
        'akun-gmail-anda@gmail.com',
        'your-email@gmail.com',
    ];

    public function __construct(
        protected EmailCircuitBreaker $circuitBreaker,
        protected EmailRateLimiter $rateLimiter,
    ) {}

    /**
     * Masking alamat email agar aman dicatat di log produksi.
     */
    public static function maskEmail(?string $email): string
    {
        $email = trim((string) $email);
        if ($email === '' || !str_contains($email, '@')) {
            return '***';
        }

        [$local, $domain] = explode('@', $email, 2);
        $len = strlen($local);

        if ($len <= 1) {
            return '*@' . $domain;
        }
        if ($len === 2) {
            return substr($local, 0, 1) . '*@' . $domain;
        }

        return substr($local, 0, 2) . str_repeat('*', min(5, $len - 2)) . '@' . $domain;
    }

    /**
     * Validasi kelengkapan konfigurasi SMTP sebelum mencoba pengiriman nyata.
     *
     * @return array{ok: bool, missing: array<int, string>, message?: string}
     */
    public function checkSmtpConfiguration(): array
    {
        $mailer = (string) config('mail.default', 'log');
        if ($mailer !== 'smtp') {
            return ['ok' => true, 'missing' => []];
        }

        $missing = [];
        $host = trim((string) config('mail.mailers.smtp.host', ''));
        $port = (int) config('mail.mailers.smtp.port', 0);
        $username = trim((string) config('mail.mailers.smtp.username', ''));
        $password = (string) config('mail.mailers.smtp.password', '');
        $fromAddress = strtolower(trim((string) config('mail.from.address', '')));

        if ($host === '') {
            $missing[] = 'MAIL_HOST';
        }
        if ($port <= 0) {
            $missing[] = 'MAIL_PORT';
        }
        if ($username === '' || str_starts_with($username, '@') || !filter_var($username, FILTER_VALIDATE_EMAIL)) {
            $missing[] = 'MAIL_USERNAME';
        }
        if (trim($password) === '') {
            $missing[] = 'MAIL_PASSWORD';
        }
        if ($fromAddress === '' || in_array($fromAddress, self::PLACEHOLDER_ADDRESSES, true) || !filter_var($fromAddress, FILTER_VALIDATE_EMAIL)) {
            $missing[] = 'MAIL_FROM_ADDRESS';
        }

        if (!empty($missing)) {
            return [
                'ok' => false,
                'missing' => $missing,
                'message' => 'Konfigurasi SMTP belum lengkap atau masih placeholder: ' . implode(', ', $missing),
            ];
        }

        return ['ok' => true, 'missing' => []];
    }

    /**
     * Kirim email Mailable dengan perlindungan circuit breaker dan rate limiter.
     *
     * @return array{result: string, retry_after?: int}
     */
    public function send(
        string $email,
        Mailable $mailable,
        string $priority = self::PRIORITY_CRITICAL,
        string $emailType = 'mailable'
    ): array {
        if ($guard = $this->checkGuards($email, $priority, $emailType)) {
            return $guard;
        }

        if (!$this->hasExplicitFrom($mailable) && ($globalFrom = $this->resolveGlobalFrom()) !== null) {
            $mailable->from($globalFrom->address, $globalFrom->name);
        }

        try {
            Mail::to($email)->send($mailable);

            Log::info('EmailSender: email berhasil dikirim', [
                'email' => self::maskEmail($email),
                'email_type' => $emailType,
                'status' => self::RESULT_SENT,
            ]);

            return ['result' => self::RESULT_SENT];
        } catch (\Throwable $e) {
            return $this->handleSendException($e, $email, $emailType);
        }
    }

    /**
     * Kirim email HTML mentah (untuk reset password) dengan perlindungan
     * circuit breaker dan rate limiter.
     *
     * @return array{result: string, retry_after?: int}
     */
    public function sendHtml(
        string $email,
        string $name,
        string $subject,
        string $html,
        string $priority = self::PRIORITY_CRITICAL,
        string $emailType = 'html'
    ): array {
        if ($guard = $this->checkGuards($email, $priority, $emailType)) {
            return $guard;
        }

        $globalFrom = $this->resolveGlobalFrom();

        try {
            Mail::send([], [], function ($message) use ($email, $name, $subject, $html, $globalFrom) {
                if ($globalFrom !== null) {
                    $message->from($globalFrom->address, $globalFrom->name);
                }

                $message->to($email, $name)->subject($subject)->html($html);
            });

            Log::info('EmailSender: email berhasil dikirim', [
                'email' => self::maskEmail($email),
                'email_type' => $emailType,
                'status' => self::RESULT_SENT,
            ]);

            return ['result' => self::RESULT_SENT];
        } catch (\Throwable $e) {
            return $this->handleSendException($e, $email, $emailType);
        }
    }

    /**
     * Kirim email notifikasi (MailMessage) dengan perlindungan
     * circuit breaker dan rate limiter.
     *
     * Mendukung baik template view biasa maupun markdown MailMessage standar Laravel
     * (termasuk ->line(), ->action(), ->markdown()).
     *
     * @return array{result: string, retry_after?: int}
     */
    public function sendNotification(
        string $email,
        string $name,
        MailMessage $mailMessage,
        string $priority = self::PRIORITY_NORMAL,
        string $emailType = 'notification'
    ): array {
        if ($guard = $this->checkGuards($email, $priority, $emailType)) {
            return $guard;
        }

        try {
            $mailer = $mailMessage->mailer ?? null;
            $globalFrom = $this->resolveGlobalFrom();
            $mailable = new class($mailMessage, $globalFrom) extends Mailable {
                public function __construct(
                    public MailMessage $mailMessage,
                    public ?Address $defaultFrom = null,
                ) {}

                public function envelope(): Envelope
                {
                    $hasCustomFrom = !empty($this->mailMessage->from[0])
                        && is_string($this->mailMessage->from[0])
                        && trim($this->mailMessage->from[0]) !== '';

                    $from = $hasCustomFrom
                        ? new Address(trim($this->mailMessage->from[0]), $this->mailMessage->from[1] ?? null)
                        : $this->defaultFrom;

                    $replyTo = array_map(
                        fn ($item) => new Address($item[0], $item[1] ?? null),
                        $this->mailMessage->replyTo ?? []
                    );
                    $cc = array_map(
                        fn ($item) => new Address($item[0], $item[1] ?? null),
                        $this->mailMessage->cc ?? []
                    );
                    $bcc = array_map(
                        fn ($item) => new Address($item[0], $item[1] ?? null),
                        $this->mailMessage->bcc ?? []
                    );

                    return new Envelope(
                        from: $from,
                        replyTo: $replyTo,
                        cc: $cc,
                        bcc: $bcc,
                        subject: $this->mailMessage->subject ?: config('app.name', 'C.A.F.E.'),
                    );
                }

                public function content(): Content
                {
                    $data = $this->mailMessage->data();

                    if ($this->mailMessage->view) {
                        $view = $this->mailMessage->view;

                        return new Content(
                            view: is_array($view) ? ($view['html'] ?? $view[0] ?? null) : $view,
                            text: is_array($view) ? ($view['text'] ?? $view[1] ?? null) : null,
                            with: $data,
                        );
                    }

                    return new Content(
                        markdown: $this->mailMessage->markdown ?? 'notifications::email',
                        with: $data,
                    );
                }

                public function attachments(): array
                {
                    return [];
                }
            };

            if (!is_null($mailMessage->priority)) {
                $mailable->priority($mailMessage->priority);
            }

            Mail::mailer($mailer)->to($email, $name)->send($mailable);

            Log::info('EmailSender: email berhasil dikirim', [
                'email' => self::maskEmail($email),
                'email_type' => $emailType,
                'status' => self::RESULT_SENT,
            ]);

            return ['result' => self::RESULT_SENT];
        } catch (\Throwable $e) {
            return $this->handleSendException($e, $email, $emailType);
        }
    }

    /**
     * Ambil alamat pengirim global dari konfigurasi Laravel (tanpa hardcode).
     */
    private function resolveGlobalFrom(): ?Address
    {
        $address = trim((string) config('mail.from.address', ''));
        if ($address === '' || !filter_var($address, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        $name = config('mail.from.name');
        $name = is_string($name) && trim($name) !== '' ? trim($name) : null;

        return new Address($address, $name);
    }

    /**
     * Periksa apakah Mailable sudah mendefinisikan alamat pengirim sendiri.
     */
    private function hasExplicitFrom(Mailable $mailable): bool
    {
        if (!empty($mailable->from)) {
            return true;
        }

        return method_exists($mailable, 'envelope') && $mailable->envelope()->from !== null;
    }

    /**
     * Periksa circuit breaker, kelengkapan SMTP, dan rate limiter (tepat 1x per email).
     *
     * @return array{result: string, retry_after: int}|null
     */
    private function checkGuards(string $email, string $priority, string $emailType): ?array
    {
        if ($this->circuitBreaker->isPaused()) {
            $reason = $this->circuitBreaker->getReason() ?? 'tidak diketahui';
            Log::warning('EmailSender: email ditunda karena circuit breaker aktif', [
                'email' => self::maskEmail($email),
                'email_type' => $emailType,
                'status' => self::RESULT_DEFERRED,
                'priority' => $priority,
                'reason' => $reason,
                'retry_after' => 60,
            ]);

            return [
                'result' => self::RESULT_DEFERRED,
                'retry_after' => 60,
                'reason' => $reason,
            ];
        }

        $smtpConfig = $this->checkSmtpConfiguration();
        if (!$smtpConfig['ok']) {
            Log::error('EmailSender: konfigurasi SMTP tidak lengkap', [
                'email' => self::maskEmail($email),
                'email_type' => $emailType,
                'status' => self::RESULT_FAILED,
                'reason' => 'smtp_config_incomplete',
                'missing' => $smtpConfig['missing'],
                'mailer' => config('mail.default'),
                'host' => config('mail.mailers.smtp.host'),
                'port' => config('mail.mailers.smtp.port'),
            ]);

            throw new \RuntimeException($smtpConfig['message']);
        }

        $rateCheck = $this->rateLimiter->check($priority);
        if (!$rateCheck['allowed']) {
            Log::warning('EmailSender: email ditunda karena rate limiter global', [
                'email' => self::maskEmail($email),
                'email_type' => $emailType,
                'status' => self::RESULT_DEFERRED,
                'priority' => $priority,
                'reason' => 'rate_limit_exceeded',
                'retry_after' => $rateCheck['retry_after'],
            ]);

            return [
                'result' => self::RESULT_DEFERRED,
                'retry_after' => $rateCheck['retry_after'],
                'reason' => 'rate_limit_exceeded',
            ];
        }

        return null;
    }

    /**
     * @return array{result: string, retry_after: int, reason: string}
     */
    private function handleSendException(\Throwable $e, string $email, string $emailType): array
    {
        $smtpCode = $this->circuitBreaker->extractSmtpCode($e);

        if ($this->circuitBreaker->isDailyLimitExceeded($e)) {
            $this->rateLimiter->releaseSlot();
            $reason = $this->circuitBreaker->getReason() ?? '550_5_4_5';
            $this->circuitBreaker->pause($reason);

            Log::warning('EmailSender: email ditunda karena batas harian Gmail 550 5.4.5', [
                'email' => self::maskEmail($email),
                'email_type' => $emailType,
                'status' => self::RESULT_DEFERRED,
                'reason' => $reason,
                'retry_after' => 60,
                'exception_class' => get_class($e),
                'smtp_code' => $smtpCode ?? '550 5.4.5',
            ]);

            return [
                'result' => self::RESULT_DEFERRED,
                'retry_after' => 60,
                'reason' => $reason,
            ];
        }

        Log::error('EmailSender: pengiriman SMTP gagal', [
            'email' => self::maskEmail($email),
            'email_type' => $emailType,
            'status' => self::RESULT_FAILED,
            'reason' => 'smtp_error',
            'smtp_code' => $smtpCode,
            'mailer' => config('mail.default'),
            'host' => config('mail.mailers.smtp.host'),
            'port' => config('mail.mailers.smtp.port'),
            'scheme' => config('mail.mailers.smtp.scheme'),
            'exception_class' => get_class($e),
        ]);

        throw $e;
    }
}
