<?php

namespace App\Http\Controllers\Learning;

use App\Models\LearningModule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Modul onboarding Git/GitHub: teks markdown, tautan video, dan contoh PR. */
class LearningController
{
    public function index()
    {
        return ['data' => LearningModule::where('is_published', true)->orderBy('position')
            ->get(['slug', 'title', 'summary', 'video_url', 'position'])];
    }

    public function show(LearningModule $module)
    {
        abort_unless($module->is_published, 404);

        return ['data' => $module->only(['slug', 'title', 'summary', 'body', 'video_url', 'example_pr_url'])];
    }

    public function progress(Request $request)
    {
        return ['data' => DB::table('learning_progress')
            ->join('learning_modules', 'learning_modules.id', '=', 'learning_progress.learning_module_id')
            ->where('user_id', $request->user()->id)->pluck('slug')];
    }

    public function complete(Request $request, LearningModule $module)
    {
        abort_unless($module->is_published, 404);
        DB::table('learning_progress')->insertOrIgnore([
            'user_id' => $request->user()->id,
            'learning_module_id' => $module->id,
            'completed_at' => now(),
        ]);

        return response()->noContent();
    }

    public function store(Request $request)
    {
        $module = LearningModule::create($this->validated($request, creating: true));

        return response()->json(['data' => ['slug' => $module->slug]], 201);
    }

    public function update(Request $request, LearningModule $module)
    {
        $module->update($this->validated($request, creating: false, module: $module));

        return response()->noContent();
    }

    private function validated(Request $request, bool $creating, ?LearningModule $module = null): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'slug' => [$required, 'string', 'max:80', 'regex:/^[a-z0-9-]+$/', Rule::unique('learning_modules', 'slug')->ignore($module?->id)],
            'title' => [$required, 'string', 'max:120'],
            'summary' => [$required, 'string', 'max:300'],
            'body' => [$required, 'string', 'max:20000'],
            'video_url' => ['sometimes', 'nullable', 'url:https', 'max:255'],
            'example_pr_url' => ['sometimes', 'nullable', 'url:https', 'max:255'],
            'position' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'is_published' => ['sometimes', 'boolean'],
        ]);
    }
}
