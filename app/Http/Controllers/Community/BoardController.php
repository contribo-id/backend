<?php

namespace App\Http\Controllers\Community;

use App\Models\BoardTask;
use App\Models\Project;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Kanban sederhana (todo, doing, review, done) untuk tim project. */
class BoardController
{
    public function index(Request $request, Project $project)
    {
        abort_unless($project->isTeam($request->user()), 403);
        $tasks = BoardTask::with('assignee')->where('project_id', $project->id)->orderBy('position')->orderBy('id')->get();

        return ['data' => collect(config('contribo.board_statuses'))->mapWithKeys(fn ($status) => [
            $status => $tasks->where('status', $status)->map(fn ($t) => $this->present($t))->values(),
        ])];
    }

    public function store(Request $request, Project $project)
    {
        abort_unless($project->isTeam($request->user()), 403);
        $data = $this->validated($request, $project, creating: true);
        $status = $data['status'] ?? 'todo';

        $task = BoardTask::create([
            ...$data,
            'project_id' => $project->id,
            'status' => $status,
            'position' => $data['position'] ?? (int) BoardTask::where('project_id', $project->id)->where('status', $status)->max('position') + 1,
        ]);

        return response()->json(['data' => $this->present($task->load('assignee'))], 201);
    }

    public function update(Request $request, BoardTask $task)
    {
        $project = $task->project()->first();
        abort_unless($project->isTeam($request->user()), 403);
        $task->update($this->validated($request, $project));

        return ['data' => $this->present($task->load('assignee'))];
    }

    public function destroy(Request $request, BoardTask $task)
    {
        abort_unless($task->project()->first()->isTeam($request->user()), 403);
        $task->delete();

        return response()->noContent();
    }

    private function validated(Request $request, Project $project, bool $creating = false): array
    {
        $data = $request->validate([
            'title' => [$creating ? 'required' : 'sometimes', 'string', 'max:200'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'status' => ['sometimes', Rule::in(config('contribo.board_statuses'))],
            'position' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'assignee' => ['sometimes', 'nullable', 'string'],
        ]);

        if (array_key_exists('assignee', $data)) {
            $assignee = $data['assignee'] ? User::where('github_login', $data['assignee'])->first() : null;
            abort_if($data['assignee'] && (! $assignee || ! $project->isTeam($assignee)), 422, 'Assignee bukan anggota tim.');
            $data['assignee_id'] = $assignee?->id;
            unset($data['assignee']);
        }

        return $data;
    }

    private function present(BoardTask $task): array
    {
        return [
            ...$task->only(['id', 'title', 'description', 'status', 'position']),
            'assignee' => $task->assignee?->github_login,
        ];
    }
}
