<?php

namespace App\Http\Controllers\Moderation;

use App\Models\Project;
use App\Models\ProjectProposal;
use App\Models\Reply;
use App\Models\Report;
use App\Models\Testimonial;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Masukan dari komunitas: laporan konten, usulan project, dan template issue/PR. */
class ReportController
{
    public const TARGETS = [
        'thread' => Thread::class,
        'reply' => Reply::class,
        'testimonial' => Testimonial::class,
        'project' => Project::class,
        'user' => User::class,
    ];

    public function store(Request $request)
    {
        $data = $request->validate([
            'target_type' => ['required', Rule::in(array_keys(self::TARGETS))],
            'target_id' => ['required', 'integer'],
            'reason' => ['required', Rule::in(['spam', 'abuse', 'plagiarism', 'inappropriate', 'other'])],
            'details' => ['nullable', 'string', 'max:1000'],
        ]);

        abort_unless(self::TARGETS[$data['target_type']]::whereKey($data['target_id'])->exists(), 404);

        // Satu laporan terbuka per pelapor per target.
        $report = Report::firstOrCreate(
            ['reporter_id' => $request->user()->id, 'target_type' => $data['target_type'], 'target_id' => $data['target_id'], 'status' => 'open'],
            ['reason' => $data['reason'], 'details' => $data['details'] ?? null],
        );

        return response()->json(['data' => ['id' => $report->id]], 201);
    }

    public function propose(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:60', 'regex:/^[a-z0-9][a-z0-9-]*$/'],
            'category' => ['required', Rule::in(config('contribo.categories'))],
            'description' => ['required', 'string', 'max:500'],
        ]);

        $pending = ProjectProposal::where('user_id', $request->user()->id)->where('status', 'pending')->exists();
        abort_if($pending, 422, 'Masih ada usulan yang menunggu keputusan.');

        $proposal = ProjectProposal::create([...$data, 'user_id' => $request->user()->id, 'status' => 'pending']);

        return response()->json(['data' => $proposal->only(['id', 'name', 'status'])], 201);
    }

    public function templates()
    {
        return ['data' => collect(glob(resource_path('templates/*.md')))->map(fn ($path) => [
            'name' => basename($path, '.md'),
            'content' => file_get_contents($path),
        ])];
    }
}
