<?php

namespace App\Http\Controllers\Catalog;

use App\Models\ChecklistProgress;
use App\Models\Project;
use Illuminate\Http\Request;

/** Progres pengguna pada panduan kontribusi (fork, branch, PR, review) sebuah project. */
class ChecklistController
{
    public function show(Request $request, Project $project)
    {
        $done = ChecklistProgress::where('user_id', $request->user()->id)->where('project_id', $project->id)->value('completed_steps');

        return $this->present($project, $done ?? []);
    }

    public function update(Request $request, Project $project)
    {
        $data = $request->validate([
            'completed_steps' => ['present', 'array'],
            'completed_steps.*' => ['integer', 'distinct', 'min:0', 'max:'.(count($project->steps()) - 1)],
        ]);

        ChecklistProgress::updateOrCreate(
            ['user_id' => $request->user()->id, 'project_id' => $project->id],
            ['completed_steps' => array_values($data['completed_steps'])],
        );

        return $this->present($project, array_values($data['completed_steps']));
    }

    private function present(Project $project, array $done): array
    {
        return ['data' => collect($project->steps())->map(fn ($title, $index) => [
            'index' => $index,
            'title' => $title,
            'done' => in_array($index, $done),
        ])->values()];
    }
}
