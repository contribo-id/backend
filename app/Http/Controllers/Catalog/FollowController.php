<?php

namespace App\Http\Controllers\Catalog;

use App\Models\Project;
use Illuminate\Http\Request;

/** Follow project untuk menerima notifikasi good first issue baru. */
class FollowController
{
    public function index(Request $request)
    {
        return ['data' => $request->user()->followedProjects()->get()->map->only(['id', 'slug', 'title', 'category'])];
    }

    public function store(Request $request, Project $project)
    {
        $request->user()->followedProjects()->syncWithoutDetaching([$project->id]);

        return response()->noContent();
    }

    public function destroy(Request $request, Project $project)
    {
        $request->user()->followedProjects()->detach($project->id);

        return response()->noContent();
    }
}
