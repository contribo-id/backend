<?php

namespace App\Http\Controllers\Community;

use App\Models\Project;
use App\Models\Reply;
use App\Models\Thread;
use App\Models\User;
use App\Services\GitHub\PayloadReducer;
use App\Services\Notifications\Notifier;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** Forum diskusi berutas per project untuk koordinasi dan tanya jawab. */
class ForumController
{
    public function __construct(private Notifier $notifier) {}

    public function index(Project $project)
    {
        $threads = Thread::with('user')->where('project_id', $project->id)->whereNull('hidden_at')
            ->withCount(['replies' => fn ($q) => $q->whereNull('hidden_at')])
            ->orderByDesc('last_activity_at')->paginate(20);

        return [
            'data' => collect($threads->items())->map(fn (Thread $t) => [
                'id' => $t->id,
                'title' => $t->title,
                'author' => $t->user?->github_login,
                'is_locked' => $t->is_locked,
                'reply_count' => $t->replies_count,
                'last_activity_at' => $t->last_activity_at,
            ]),
            'meta' => ['current_page' => $threads->currentPage(), 'total' => $threads->total()],
        ];
    }

    public function show(Thread $thread)
    {
        $this->assertVisible($thread);
        $replies = $thread->replies()->with('user')->orderBy('id')->get();

        return ['data' => [
            'id' => $thread->id,
            'title' => $thread->title,
            'body' => $thread->body,
            'author' => $thread->user()->value('github_login'),
            'is_locked' => $thread->is_locked,
            'created_at' => $thread->created_at,
            'project' => $thread->project()->select(['id', 'slug', 'title'])->first(),
            'replies' => $this->tree($replies),
        ]];
    }

    public function store(Request $request, Project $project)
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'min:5', 'max:200'],
            'body' => ['required', 'string', 'max:10000'],
        ]);

        $thread = Thread::create([...$data, 'project_id' => $project->id, 'user_id' => $request->user()->id, 'last_activity_at' => now()]);
        $this->notifyMentions($request->user(), $data['body'], $thread);

        return response()->json(['data' => ['id' => $thread->id]], 201);
    }

    public function reply(Request $request, Thread $thread)
    {
        $this->assertVisible($thread);
        abort_if($thread->is_locked, 403, 'Diskusi ini sudah dikunci.');

        $data = $request->validate([
            'body' => ['required', 'string', 'max:10000'],
            // Induk harus berada di utas yang sama.
            'parent_id' => ['nullable', 'integer', "exists:replies,id,thread_id,{$thread->id}"],
        ]);

        $reply = $thread->replies()->create([...$data, 'user_id' => $request->user()->id]);
        $thread->update(['last_activity_at' => now()]);

        $targets = collect([$thread->user_id, isset($data['parent_id']) ? Reply::whereKey($data['parent_id'])->value('user_id') : null])
            ->filter()->unique()->reject(fn ($id) => $id === $request->user()->id);
        $this->notifier->send(User::whereKey($targets->all())->get(), 'thread_reply', "{$request->user()->github_login} membalas: {$thread->title}", $this->url($thread));
        $this->notifyMentions($request->user(), $data['body'], $thread);

        return response()->json(['data' => ['id' => $reply->id]], 201);
    }

    public function update(Request $request, Thread $thread)
    {
        abort_unless($this->canModerate($request->user(), $thread), 403);
        $data = $request->validate(['is_locked' => ['required', 'boolean']]);
        $thread->update($data);

        return response()->noContent();
    }

    // Konten disembunyikan, bukan dihapus, agar tetap bisa ditinjau moderator.
    public function destroy(Request $request, Thread $thread)
    {
        abort_unless($thread->user_id === $request->user()->id || $this->canModerate($request->user(), $thread), 403);
        $thread->update(['hidden_at' => now()]);

        return response()->noContent();
    }

    public function destroyReply(Request $request, Reply $reply)
    {
        abort_unless($reply->user_id === $request->user()->id || $this->canModerate($request->user(), $reply->thread()->first()), 403);
        $reply->update(['hidden_at' => now()]);

        return response()->noContent();
    }

    private function canModerate(User $user, Thread $thread): bool
    {
        return $user->isAdmin() || $thread->project()->first()->isMaintainer($user);
    }

    private function assertVisible(Thread $thread): void
    {
        abort_if($thread->hidden_at || ! $thread->project()->where('is_active', true)->exists(), 404);
    }

    /** Balasan tersembunyi tetap menjadi simpul agar anaknya tidak ikut hilang. */
    private function tree(Collection $replies, ?int $parentId = null, int $depth = 0): array
    {
        return $replies->where('parent_id', $parentId)->map(fn (Reply $r) => [
            'id' => $r->id,
            'body' => $r->hidden_at ? null : $r->body,
            'author' => $r->hidden_at ? null : $r->user?->github_login,
            'hidden' => $r->hidden_at !== null,
            'created_at' => $r->created_at,
            'replies' => $depth < 20 ? $this->tree($replies, $r->id, $depth + 1) : [],
        ])->values()->all();
    }

    private function notifyMentions(User $author, string $body, Thread $thread): void
    {
        $users = User::whereIn('github_login', PayloadReducer::mentions($body))->whereKeyNot($author->id)->get();
        $this->notifier->send($users, 'mention', "{$author->github_login} menyebut kamu: {$thread->title}", $this->url($thread));
    }

    private function url(Thread $thread): string
    {
        return rtrim(config('contribo.frontend_url'), '/')."/threads/{$thread->id}";
    }
}
