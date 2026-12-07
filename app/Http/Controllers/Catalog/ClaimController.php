<?php

namespace App\Http\Controllers\Catalog;

use App\Exceptions\ApiException;
use App\Models\Issue;
use App\Models\IssueClaim;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Klaim issue: mencegah dua orang mengerjakan hal yang sama tanpa saling tahu. */
class ClaimController
{
    public function index(Request $request)
    {
        $claims = $request->user()->claims()->with('issue.project')->latest()->limit(50)->get();

        return ['data' => $claims->map(fn (IssueClaim $claim) => [
            'id' => $claim->id,
            'status' => $claim->status,
            'expires_at' => $claim->expires_at,
            'issue' => [
                'id' => $claim->issue->id,
                'title' => $claim->issue->title,
                'url' => $claim->issue->url(),
                'project' => $claim->issue->project->slug,
            ],
        ])];
    }

    public function store(Request $request, Issue $issue)
    {
        abort_unless($issue->project()->where('is_active', true)->exists(), 404);

        if ($issue->state !== 'open') {
            throw new ApiException('issue_closed', 'Issue ini sudah ditutup.');
        }

        try {
            $claim = DB::transaction(function () use ($request, $issue) {
                // Kunci baris user agar batas klaim tidak bisa ditembus request paralel.
                $user = User::whereKey($request->user()->id)->lockForUpdate()->first();

                if ($user->claims()->where('status', 'active')->count() >= config('contribo.claim_max_active')) {
                    throw new ApiException('claim_limit_reached', 'Batas klaim aktif sudah tercapai.');
                }

                return $user->claims()->create([
                    'issue_id' => $issue->id,
                    'status' => 'active',
                    'expires_at' => now()->addDays(config('contribo.claim_days')),
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            throw new ApiException('issue_already_claimed', 'Issue ini sudah diklaim.');
        }

        return response()->json(['data' => $claim->only(['id', 'issue_id', 'status', 'expires_at'])], 201);
    }

    public function destroy(Request $request, Issue $issue)
    {
        $request->user()->claims()->where('issue_id', $issue->id)->where('status', 'active')
            ->firstOrFail()->update(['status' => 'released']);

        return response()->noContent();
    }
}
