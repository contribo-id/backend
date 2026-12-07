<?php

namespace App\Services\Portfolio;

use App\Models\PullRequest;
use App\Models\User;

/** Menautkan PR yang sudah tercatat (berdasarkan ID GitHub) ke akun yang baru login. */
class AccountLinker
{
    public function __construct(private BadgeService $badges) {}

    public function link(User $user): void
    {
        PullRequest::where('author_github_id', $user->github_id)->whereNull('author_user_id')->update(['author_user_id' => $user->id]);
        $this->badges->sync($user);
    }
}
