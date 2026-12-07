<?php

namespace App\Services\Portfolio;

use App\Models\User;

/** Badge dihitung ulang dari fakta, sehingga ikut dicabut bila verifikasinya dicabut. */
class BadgeService
{
    public function sync(User $user): void
    {
        $verified = $user->pullRequests()->where('verification_status', 'verified')->with('project')->get();

        $earned = array_keys(array_filter([
            'first-contribution' => $verified->count() >= 1,
            'five-contributions' => $verified->count() >= 5,
            'multi-discipline' => $verified->pluck('project.category')->unique()->count() >= 2,
            'mentor-endorsed' => $user->testimonials()->where('is_recommendation', true)->whereNull('hidden_at')->exists(),
        ]));

        $user->badges()->whereNotIn('badge', $earned)->delete();

        foreach ($earned as $badge) {
            $user->badges()->firstOrCreate(['badge' => $badge], ['awarded_at' => now()]);
        }
    }
}
