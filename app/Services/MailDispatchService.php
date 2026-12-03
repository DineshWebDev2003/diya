<?php

namespace App\Services;

use App\Jobs\SendQueuedMail;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

class MailDispatchService
{
    /**
     * Send OTP email while protecting shared-hosting SMTP limits.
     * If SMTP is rate-limited, queue-backed, or throws, queues the job
     * and automatically raises a fallback SupportTicket.
     *
     * @return array{queued: bool, fallback_ticket_raised: bool}
     */
    public static function sendOtp(string $toEmail, Mailable $mailable, ?int $userId = null): array
    {
        $hourlyKey = 'mumuhost-smtp-hourly';
        $maxHourly = 45;
        $pendingJobs = 0;

        try {
            $pendingJobs = DB::table('jobs')->count();
        } catch (\Throwable) {
            $pendingJobs = 0;
        }

        if (RateLimiter::tooManyAttempts($hourlyKey, $maxHourly) || $pendingJobs >= 5) {
            SendQueuedMail::dispatch($toEmail, $mailable, null, null, true, $userId)
                ->delay(now()->addSeconds(15));
            SendQueuedMail::raiseOtpFallbackTicket(
                $toEmail,
                $userId,
                'OTP queued to avoid shared-hosting SMTP rate limit.'
            );

            return ['queued' => true, 'fallback_ticket_raised' => true];
        }

        try {
            SendQueuedMail::applySmtpConfig();
            RateLimiter::hit($hourlyKey, 3600);
            Mail::to($toEmail)->send($mailable);

            return ['queued' => false, 'fallback_ticket_raised' => false];
        } catch (\Throwable $e) {
            Log::warning("Direct OTP mail failed for {$toEmail}, queueing with fallback ticket: " . $e->getMessage());

            SendQueuedMail::dispatch($toEmail, $mailable, null, null, true, $userId)
                ->delay(now()->addSeconds(30));
            SendQueuedMail::raiseOtpFallbackTicket(
                $toEmail,
                $userId,
                'OTP queued after SMTP error: ' . $e->getMessage()
            );

            return ['queued' => true, 'fallback_ticket_raised' => true];
        }
    }

    /**
     * Send notification email immediately when under shared-hosting SMTP limits,
     * and fall back to the database queue when rate-limited or if SMTP throws.
     */
    public static function queueRaw(string $toEmail, string $subject, string $body): void
    {
        $hourlyKey = 'mumuhost-smtp-hourly';
        $maxHourly = 45;
        $pendingJobs = 0;

        try {
            $pendingJobs = DB::table('jobs')->count();
        } catch (\Throwable) {
            $pendingJobs = 0;
        }

        if (RateLimiter::tooManyAttempts($hourlyKey, $maxHourly) || $pendingJobs >= 5) {
            SendQueuedMail::dispatch($toEmail, null, $subject, $body, false, null)
                ->delay(now()->addSeconds(15));
            return;
        }

        try {
            SendQueuedMail::applySmtpConfig();
            RateLimiter::hit($hourlyKey, 3600);
            Mail::raw($body, function ($message) use ($toEmail, $subject) {
                $message->to($toEmail)->subject($subject);
            });
        } catch (\Throwable $e) {
            Log::warning("Direct notification mail failed for {$toEmail}, queueing: " . $e->getMessage());
            SendQueuedMail::dispatch($toEmail, null, $subject, $body, false, null)
                ->delay(now()->addSeconds(30));
        }
    }
}
