<?php

namespace App\Services;

use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;

class EmailSender
{
    private const RESULT_SENT = 'sent';
    private const RESULT_DEFERRED = 'deferred';
    private const RESULT_FAILED = 'failed';

    public function __construct(
        protected EmailCircuitBreaker $circuitBreaker,
        protected EmailRateLimiter $rateLimiter,
    ) {}

    /**
     * Kirim email Mailable dengan perlindungan circuit breaker dan rate limiter.
     *
     * @return array{result: string, retry_after?: int}
     *   result: 'sent' | 'deferred' | 'failed'
     */
    public function send(string $email, Mailable $mailable): array
    {
        // 1. Cek circuit breaker — jika paused, jangan kirim
        if ($this->circuitBreaker->isPaused()) {
            $reason = $this->circuitBreaker->getReason() ?? 'tidak diketahui';
            Log::warning('EmailSender: email ditunda karena circuit breaker aktif', [
                'email' => $email,
                'reason' => $reason,
            ]);

            return [
                'result' => self::RESULT_DEFERRED,
                'retry_after' => 60,
            ];
        }

        // 2. Cek rate limiter global — jika terlampaui, jangan kirim
        $rateCheck = $this->rateLimiter->check();
        if (!$rateCheck['allowed']) {
            Log::warning('EmailSender: email ditunda karena rate limiter global', [
                'email' => $email,
                'retry_after' => $rateCheck['retry_after'],
            ]);

            return [
                'result' => self::RESULT_DEFERRED,
                'retry_after' => $rateCheck['retry_after'],
            ];
        }

        // 3. Coba kirim email
        try {
            Mail::to($email)->send($mailable);

            return ['result' => self::RESULT_SENT];
        } catch (\Throwable $e) {
            // 4. Jika 550 5.4.5 (batas harian Gmail), aktifkan circuit breaker
            if ($this->circuitBreaker->isDailyLimitExceeded($e)) {
                $this->circuitBreaker->pause($this->circuitBreaker->getReason() ?? '550_5_4_5');

                return [
                    'result' => self::RESULT_DEFERRED,
                    'retry_after' => 60,
                ];
            }

            // 5. Error SMTP lainnya — lempar exception untuk retry normal
            throw $e;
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
        string $html
    ): array {
        // 1. Cek circuit breaker
        if ($this->circuitBreaker->isPaused()) {
            Log::warning('EmailSender: email ditunda karena circuit breaker aktif', [
                'email' => $email,
                'reason' => $this->circuitBreaker->getReason() ?? 'tidak diketahui',
            ]);

            return [
                'result' => self::RESULT_DEFERRED,
                'retry_after' => 60,
            ];
        }

        // 2. Cek rate limiter global
        $rateCheck = $this->rateLimiter->check();
        if (!$rateCheck['allowed']) {
            Log::warning('EmailSender: email ditunda karena rate limiter global', [
                'email' => $email,
                'retry_after' => $rateCheck['retry_after'],
            ]);

            return [
                'result' => self::RESULT_DEFERRED,
                'retry_after' => $rateCheck['retry_after'],
            ];
        }

        // 3. Coba kirim email
        try {
            Mail::send([], [], function ($message) use ($email, $name, $subject, $html) {
                $message->to($email, $name)->subject($subject)->html($html);
            });

            return ['result' => self::RESULT_SENT];
        } catch (\Throwable $e) {
            // 4. Jika 550 5.4.5 (batas harian Gmail), aktifkan circuit breaker
            if ($this->circuitBreaker->isDailyLimitExceeded($e)) {
                $this->circuitBreaker->pause($this->circuitBreaker->getReason() ?? '550_5_4_5');

                return [
                    'result' => self::RESULT_DEFERRED,
                    'retry_after' => 60,
                ];
            }

            // 5. Error SMTP lainnya — lempar exception untuk retry normal
            throw $e;
        }
    }

    /**
     * Kirim email notifikasi (MailMessage) dengan perlindungan
     * circuit breaker dan rate limiter.
     *
     * @return array{result: string, retry_after?: int}
     *   result: 'sent' | 'deferred' | 'failed'
     */
    public function sendNotification(string $email, string $name, MailMessage $mailMessage): array
    {
        // 1. Cek circuit breaker
        if ($this->circuitBreaker->isPaused()) {
            Log::warning('EmailSender: notifikasi email ditunda karena circuit breaker aktif', [
                'email' => $email,
                'reason' => $this->circuitBreaker->getReason() ?? 'tidak diketahui',
            ]);

            return [
                'result' => self::RESULT_DEFERRED,
                'retry_after' => 60,
            ];
        }

        // 2. Cek rate limiter global
        $rateCheck = $this->rateLimiter->check();
        if (!$rateCheck['allowed']) {
            Log::warning('EmailSender: notifikasi email ditunda karena rate limiter global', [
                'email' => $email,
                'retry_after' => $rateCheck['retry_after'],
            ]);

            return [
                'result' => self::RESULT_DEFERRED,
                'retry_after' => $rateCheck['retry_after'],
            ];
        }

        // 3. Coba kirim email
        try {
            $view = $mailMessage->markdown ?: $mailMessage->view;

            // Bangun Mailable yang mencakup konten dari MailMessage
            $mailable = new class($view, $mailMessage->viewData, $mailMessage->subject) extends Mailable {
                public $view;
                public $data;
                public $subject;

                public function __construct($view, $data, $subject)
                {
                    $this->view = $view;
                    $this->data = $data;
                    $this->subject = $subject;
                }

                public function envelope(): Envelope
                {
                    return new Envelope(subject: $this->subject);
                }

                public function content(): Content
                {
                    return new Content(
                        view: $this->view,
                        data: $this->data,
                    );
                }

                public function attachments(): array
                {
                    return [];
                }
            };

            Mail::to($email, $name)->send($mailable);

            return ['result' => self::RESULT_SENT];
        } catch (\Throwable $e) {
            // 4. Jika 550 5.4.5 (batas harian Gmail), aktifkan circuit breaker
            if ($this->circuitBreaker->isDailyLimitExceeded($e)) {
                $this->circuitBreaker->pause($this->circuitBreaker->getReason() ?? '550_5_4_5');

                return [
                    'result' => self::RESULT_DEFERRED,
                    'retry_after' => 60,
                ];
            }

            // 5. Error SMTP lainnya — lempar exception untuk retry normal
            throw $e;
        }
    }
}
