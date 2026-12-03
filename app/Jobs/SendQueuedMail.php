<?php

namespace App\Jobs;

use App\Models\SiteSetting;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class SendQueuedMail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [30, 120, 300];

    public function __construct(
        public string $toEmail,
        public ?Mailable $mailable = null,
        public ?string $rawSubject = null,
        public ?string $rawBody = null,
        public bool $isOtp = false,
        public ?int $fallbackUserId = null,
    ) {}

    public function handle(): void
    {
        self::applySmtpConfig();

        if ($this->mailable !== null) {
            Mail::to($this->toEmail)->send($this->mailable);
        } elseif ($this->rawSubject !== null && $this->rawBody !== null) {
            Mail::raw($this->rawBody, function ($message) {
                $message->to($this->toEmail)->subject($this->rawSubject);
            });
        }
    }

    public function failed(\Throwable $e): void
    {
        Log::warning("Queued mail failed for {$this->toEmail}: " . $e->getMessage());

        if ($this->isOtp) {
            self::raiseOtpFallbackTicket(
                $this->toEmail,
                $this->fallbackUserId,
                'OTP email delivery failed after retries: ' . $e->getMessage()
            );
        }
    }

    public static function applySmtpConfig(): void
    {
        $smtpUser = SiteSetting::where('key', 'mail_username')->value('value');
        $smtpPass = SiteSetting::where('key', 'mail_password')->value('value');
        $smtpHost = SiteSetting::where('key', 'mail_host')->value('value') ?: config('mail.mailers.smtp.host', 'mail.diyamatrimony.in');
        $smtpPort = (int) (SiteSetting::where('key', 'mail_port')->value('value') ?: config('mail.mailers.smtp.port', 465));
        $smtpScheme = SiteSetting::where('key', 'mail_scheme')->value('value') ?: ($smtpPort === 465 ? 'smtps' : 'smtp');
        $fromName = SiteSetting::where('key', 'mail_from_name')->value('value') ?: config('mail.from.name', 'Diya Matrimony');

        if (!empty($smtpUser) && !empty($smtpPass)) {
            config([
                'mail.default' => 'smtp',
                'mail.mailers.smtp.transport' => 'smtp',
                'mail.mailers.smtp.scheme' => $smtpScheme,
                'mail.mailers.smtp.host' => $smtpHost,
                'mail.mailers.smtp.port' => $smtpPort,
                'mail.mailers.smtp.username' => $smtpUser,
                'mail.mailers.smtp.password' => $smtpPass,
                'mail.from.address' => $smtpUser,
                'mail.from.name' => $fromName,
            ]);
        }
    }

    public static function raiseOtpFallbackTicket(string $email, ?int $userId, string $reason): void
    {
        try {
            $ticketUserId = $userId ?: User::where('role', 'admin')->value('id');
            if (!$ticketUserId) {
                return;
            }

            SupportTicket::create([
                'user_id' => $ticketUserId,
                'category' => 'OTP Fallback',
                'subject' => "OTP Queued / Fallback Alert: {$email}",
                'message' => "Automatic fallback ticket raised.\nEmail: {$email}\nReason: {$reason}",
                'status' => 'open',
            ]);
        } catch (\Throwable $ex) {
            Log::error('Failed to raise OTP fallback ticket: ' . $ex->getMessage());
        }
    }
}
