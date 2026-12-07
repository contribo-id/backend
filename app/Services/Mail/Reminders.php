<?php

namespace App\Services\Mail;

use App\Models\EmailLog;
use App\Models\IssueClaim;
use App\Models\PullRequest;
use App\Models\User;
use App\Services\Notifications\Notifier;

/** Dua email yang diizinkan PRD (F10): pengingat klaim dan ringkasan harian maintainer. */
class Reminders
{
    public function __construct(private QuotaMailer $mailer, private Notifier $notifier) {}

    /** Diingatkan sekali, dua hari sebelum klaim dilepas (hari ke-5 dari 7). */
    public function claims(): int
    {
        $due = IssueClaim::with(['issue.project', 'user'])
            ->where('status', 'active')->whereNull('reminded_at')
            ->whereBetween('expires_at', [now(), now()->addDays(2)])
            ->oldest('expires_at')->get();

        $count = 0;
        foreach ($due as $claim) {
            $user = $claim->user;
            $message = "Klaim kamu atas \"{$claim->issue->title}\" berakhir {$claim->expires_at->toDateString()}.";

            if ($user->email && ! $user->suspended_at && ! $this->mailer->send(
                $user, 'claim_reminder', 'Pengingat klaim issue di contribo',
                "{$message}\n\nBuka PR sebelum tanggal itu, atau lepaskan klaimnya.\n{$claim->issue->url()}",
            )) {
                break;
            }

            $this->notifier->send(collect([$user]), 'claim_reminder', $message, $claim->issue->url());
            $claim->update(['reminded_at' => now()]);
            $count++;
        }

        return $count;
    }

    /** Satu ringkasan per maintainer per hari, berisi PR yang belum direview, paling lama dulu. */
    public function maintainerDigest(): int
    {
        $sentToday = EmailLog::where('type', 'maintainer_digest')->where('sent_at', '>=', now()->startOfDay())->pluck('user_id');
        $maintainers = User::whereHas('maintainedProjects')->whereNotNull('email')->whereNull('suspended_at')
            ->whereKeyNot($sentToday->all())->get();

        $count = 0;
        foreach ($maintainers as $user) {
            $waiting = PullRequest::with('project')
                ->whereIn('project_id', $user->maintainedProjects()->pluck('projects.id'))
                ->where('state', 'open')->whereNull('first_review_at')
                ->oldest('opened_at')->limit(10)->get();

            if ($waiting->isEmpty()) {
                continue;
            }

            $lines = $waiting->map(fn (PullRequest $pr) => sprintf(
                "- %s (menunggu %d hari)\n  %s", $pr->title, (int) $pr->opened_at->diffInDays(now()), $pr->url(),
            ))->implode("\n");

            if (! $this->mailer->send($user, 'maintainer_digest', 'PR menunggu review di contribo', "PR yang belum direview:\n\n{$lines}")) {
                break;
            }
            $count++;
        }

        return $count;
    }
}
