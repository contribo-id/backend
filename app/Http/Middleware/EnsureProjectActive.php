<?php

namespace App\Http\Middleware;

use App\Models\Project;
use Closure;
use Illuminate\Http\Request;

/** Project yang belum diaktifkan admin dianggap tidak ada oleh pengguna biasa. */
class EnsureProjectActive
{
    public function handle(Request $request, Closure $next)
    {
        $project = $request->route('project');
        abort_if($project instanceof Project && ! $project->is_active, 404);

        return $next($request);
    }
}
