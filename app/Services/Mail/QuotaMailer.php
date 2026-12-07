<?php

namespace App\Services\Mail;

use App\Models\EmailLog;
use App\Models\User;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;

/**
 * Satu pintu untuk email, dengan batas kirim agar mailbox shared hosting tidak diblokir.
 * Pada 90% batas harian email non-akun berhenti (docs/04 §5.5); sisanya cadangan.
 */
class QuotaMailer
{
    public function allowed(): bool
    {
        return EmailLog::where('sent_at', '>=', now()->subHour())->count() < config('mail.hourly_cap')
            && EmailLog::where('sent_at', '>=', now()->subDay())->count() < config('mail.daily_cap') * 0.9;
    }

    /** @return bool false bila ditahan kuota; pemanggil mencoba lagi pada jadwal berikutnya */
    public function send(User $user, string $type, string $subject, string $body): bool
    {
        if (! $this->allowed()) {
            return false;
        }

        Mail::raw($body, fn (Message $message) => $message->to($user->email)->subject($subject));
        EmailLog::create(['user_id' => $user->id, 'type' => $type, 'sent_at' => now()]);

        return true;
    }
}
