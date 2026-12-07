<?php

namespace App\Services\Portfolio;

use App\Models\PullRequest;
use App\Models\User;
use App\Services\Notifications\Notifier;
use Illuminate\Support\Facades\Cache;

/**
 * Aturan portofolio terverifikasi (docs/03 §2.1):
 * rejected bila ada penolakan; verified bila merged DAN disahkan maintainer yang bukan penulis.
 */
class VerificationService
{
    public function __construct(private BadgeService $badges, private Notifier $notifier) {}

    public function canJudge(PullRequest $pr, User $user): bool
    {
        return $user->github_id !== $pr->author_github_id
            && ! $user->suspended_at
            && $pr->project()->first()->isMaintainer($user);
    }

    public function refresh(PullRequest $pr): void
    {
        $pr->refresh();
        $status = match (true) {
            $pr->invalid_by !== null => 'rejected',
            $pr->state === 'merged' && $pr->valid_by !== null => 'verified',
            default => 'pending',
        };

        // Pengesahan baru hanya berlaku di project aktif. Yang sudah terverifikasi tidak dicabut
        // saat project dinonaktifkan, agar riwayat portofolio kontributor tidak hilang.
        if ($status === 'verified' && $pr->verification_status !== 'verified' && ! $pr->project()->value('is_active')) {
            $status = 'pending';
        }

        if ($status === $pr->verification_status) {
            return;
        }

        $pr->update(['verification_status' => $status, 'verified_at' => $status === 'verified' ? now() : null]);

        $author = $pr->author_user_id ? User::find($pr->author_user_id) : null;
        if (! $author) {
            return;
        }

        $this->badges->sync($author);
        Cache::forget("portfolio:{$author->id}");

        if ($status === 'verified') {
            $this->notifier->send(collect([$author]), 'pr_verified', "PR kamu terverifikasi: {$pr->title}", $pr->load('project')->url());
        }
    }
}
