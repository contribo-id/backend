<?php

namespace App\Http\Controllers\Portfolio;

use App\Models\Project;
use App\Models\Report;
use App\Models\Testimonial;
use App\Services\Notifications\Notifier;
use App\Services\Portfolio\BadgeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/** Testimoni dan rekomendasi kerja dari mentor kepada kontributor. */
class TestimonialController
{
    public function store(Request $request, string $login, BadgeService $badges, Notifier $notifier)
    {
        $data = $request->validate([
            'project' => ['required', 'string', 'exists:projects,slug'],
            'body' => ['required', 'string', 'min:20', 'max:1000'],
            'is_recommendation' => ['sometimes', 'boolean'],
        ]);

        $user = PortfolioController::publicUser($login);
        $project = Project::where('slug', $data['project'])->firstOrFail();
        $mentor = $request->user();

        abort_unless($project->isMaintainer($mentor) && $mentor->id !== $user->id, 403);
        // Testimoni harus berdasar kontribusi nyata.
        abort_unless(
            $user->pullRequests()->where('project_id', $project->id)->where('verification_status', 'verified')->exists(),
            422,
            'Kontributor belum punya PR terverifikasi di project ini.',
        );

        $testimonial = Testimonial::updateOrCreate(
            ['user_id' => $user->id, 'mentor_id' => $mentor->id, 'project_id' => $project->id],
            ['body' => $data['body'], 'is_recommendation' => $data['is_recommendation'] ?? false],
        );

        $badges->sync($user);
        Cache::forget("portfolio:{$user->id}");
        $notifier->send(collect([$user]), 'testimonial', "{$mentor->github_login} memberi kamu testimoni", rtrim(config('contribo.frontend_url'), '/')."/u/{$user->github_login}");

        return response()->json(['data' => $testimonial->only(['id', 'body', 'is_recommendation'])], 201);
    }

    /** Penerima boleh menyembunyikan testimoni dari profilnya. */
    public function update(Request $request, Testimonial $testimonial)
    {
        abort_unless($testimonial->user_id === $request->user()->id, 404);
        $data = $request->validate(['hidden' => ['required', 'boolean']]);

        // Yang disembunyikan moderator tidak boleh dimunculkan lagi oleh penerimanya.
        $moderated = Report::where('target_type', 'testimonial')->where('target_id', $testimonial->id)->where('resolution', 'hide')->exists();
        abort_if($moderated && ! $data['hidden'], 403, 'Testimoni ini disembunyikan oleh moderator.');

        $testimonial->update(['hidden_at' => $data['hidden'] ? now() : null]);
        app(BadgeService::class)->sync($request->user());
        Cache::forget("portfolio:{$testimonial->user_id}");

        return response()->noContent();
    }
}
