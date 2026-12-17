<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Moderation\ReportController;
use App\Models\Report;
use App\Models\User;
use App\Services\Portfolio\BadgeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Alur moderasi: tinjau laporan lalu abaikan, sembunyikan konten, atau suspend akun. */
class AdminModerationController
{
    public function users()
    {
        return User::query()
            ->select(['id', 'github_login', 'name', 'avatar_url', 'role', 'areas', 'consented_at', 'suspended_at', 'created_at'])
            ->withCount(['maintainedProjects', 'followedProjects'])
            ->latest('id')
            ->paginate(20)
            ->through(fn (User $user) => [
                ...$user->toArray(),
                'onboarded' => $user->isOnboarded(),
            ]);
    }

    public function reports(Request $request)
    {
        $status = $request->validate(['status' => ['nullable', Rule::in(['open', 'resolved'])]])['status'] ?? 'open';

        return Report::with('reporter:id,github_login')->where('status', $status)->oldest()->paginate(20);
    }

    public function resolve(Request $request, Report $report)
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(['dismiss', 'hide', 'suspend'])],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $target = ReportController::TARGETS[$report->target_type]::find($report->target_id);

        DB::transaction(function () use ($data, $report, $target, $request) {
            if ($data['action'] === 'hide') {
                abort_if($report->target_type === 'user', 422, 'Gunakan suspend untuk akun.');
                $report->target_type === 'project'
                    ? $target?->update(['is_active' => false])
                    : $target?->update(['hidden_at' => now()]);
            }

            if ($data['action'] === 'suspend') {
                // Yang disuspend adalah akun yang dilaporkan, atau penulis konten yang dilaporkan.
                $userId = match ($report->target_type) {
                    'user' => $target?->id,
                    'testimonial' => $target?->mentor_id,
                    'thread', 'reply' => $target?->user_id,
                    default => null,
                };
                abort_unless($userId, 422, 'Tidak ada akun yang bisa disuspend.');
                $this->suspend(User::findOrFail($userId), true, $request->user());
            }

            $report->update([
                'status' => 'resolved',
                'resolution' => $data['action'],
                'note' => $data['note'] ?? null,
                'handled_by' => $request->user()->id,
                'handled_at' => now(),
            ]);
        });

        if ($report->target_type === 'testimonial' && $target) {
            app(BadgeService::class)->sync(User::findOrFail($target->user_id));
            Cache::forget("portfolio:{$target->user_id}");
        }

        return ['data' => $report];
    }

    public function user(Request $request, User $user)
    {
        $data = $request->validate(['suspended' => ['required', 'boolean']]);
        $this->suspend($user, $data['suspended'], $request->user());

        return response()->noContent();
    }

    private function suspend(User $user, bool $suspended, User $actor): void
    {
        abort_if($user->id === $actor->id, 422, 'Tidak bisa suspend akun sendiri.');
        $user->forceFill(['suspended_at' => $suspended ? now() : null])->save();

        if ($suspended) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }
        Cache::forget("portfolio:{$user->id}");
    }
}
