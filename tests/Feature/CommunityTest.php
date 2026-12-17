<?php

namespace Tests\Feature;

use App\Jobs\SyncProject;
use App\Models\Project;
use App\Models\PullRequest;
use App\Models\User;
use App\Services\GitHub\GitHubSync;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CommunityTest extends TestCase
{
    use RefreshDatabase;

    public function test_forum_berutas_dengan_notifikasi_dan_kunci(): void
    {
        $project = Project::factory()->create();
        $author = User::factory()->onboarded()->create();
        $replier = User::factory()->onboarded()->create();

        $thread = $this->actingAs($author)->postJson("/api/v1/projects/{$project->slug}/threads", ['title' => 'Cara setup?', 'body' => 'Bantu dong'])
            ->assertCreated()->json('data.id');
        $reply = $this->actingAs($replier)->postJson("/api/v1/threads/{$thread}/replies", ['body' => 'Baca README'])->json('data.id');
        $this->actingAs($author)->postJson("/api/v1/threads/{$thread}/replies", ['body' => 'Sudah, terima kasih', 'parent_id' => $reply])->assertCreated();

        $this->getJson("/api/v1/threads/{$thread}")->assertJsonPath('data.replies.0.replies.0.body', 'Sudah, terima kasih');
        $this->assertSame(1, $author->notifications()->count());
        $this->assertSame(1, $replier->notifications()->count());

        $this->actingAs($replier)->patchJson("/api/v1/threads/{$thread}", ['is_locked' => true])->assertForbidden();
        $project->maintainers()->attach($replier);
        $this->actingAs($replier)->patchJson("/api/v1/threads/{$thread}", ['is_locked' => true])->assertNoContent();
        $this->actingAs($author)->postJson("/api/v1/threads/{$thread}/replies", ['body' => 'x'])->assertForbidden();
    }

    public function test_kanban_hanya_untuk_tim(): void
    {
        $project = Project::factory()->create();
        $member = User::factory()->onboarded()->create();
        $project->members()->attach($member);

        $this->actingAs(User::factory()->onboarded()->create())->getJson("/api/v1/projects/{$project->slug}/board")->assertForbidden();

        $task = $this->actingAs($member)->postJson("/api/v1/projects/{$project->slug}/tasks", ['title' => 'Desain halaman', 'assignee' => $member->github_login])
            ->assertCreated()->json('data.id');
        $this->actingAs($member)->patchJson("/api/v1/tasks/{$task}", ['status' => 'doing'])->assertOk();
        $this->actingAs($member)->getJson("/api/v1/projects/{$project->slug}/board")->assertJsonPath('data.doing.0.title', 'Desain halaman');
    }

    public function test_laporan_dan_moderasi(): void
    {
        config(['sanctum.stateful' => ['localhost:5173']]);
        $this->withHeader('Origin', 'http://localhost:5173');
        $this->withSession(['admin_password_authenticated' => true]);
        $project = Project::factory()->create();
        $spammer = User::factory()->onboarded()->create();
        $thread = $this->actingAs($spammer)->postJson("/api/v1/projects/{$project->slug}/threads", ['title' => 'Jual followers', 'body' => 'spam'])->json('data.id');

        $reporter = User::factory()->onboarded()->create();
        $report = $this->actingAs($reporter)
            ->postJson('/api/v1/reports', ['target_type' => 'thread', 'target_id' => $thread, 'reason' => 'spam'])->assertCreated()->json('data.id');

        $this->actingAs($spammer)->getJson('/api/v1/admin/reports')->assertForbidden();
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->getJson('/api/v1/admin/reports')
            ->assertOk()->assertJsonPath('data.0.reporter.github_login', $reporter->github_login);
        $this->actingAs(User::factory()->admin()->create())->patchJson("/api/v1/admin/reports/{$report}", ['action' => 'hide'])->assertOk();
        $this->getJson("/api/v1/threads/{$thread}")->assertNotFound();
    }

    public function test_admin_mendaftarkan_project_dan_hanya_dari_organisasi(): void
    {
        config(['sanctum.stateful' => ['localhost:5173']]);
        $this->withHeader('Origin', 'http://localhost:5173');
        $this->withSession(['admin_password_authenticated' => true]);
        Queue::fake();
        $admin = User::factory()->admin()->create();
        $data = ['title' => 'Demo', 'summary' => 'Contoh', 'category' => 'web', 'difficulty' => 'beginner', 'tech_stack' => ['React']];

        $this->actingAs($admin)->postJson('/api/v1/admin/projects', [...$data, 'full_name' => 'orang-lain/demo'])->assertUnprocessable();
        $this->actingAs($admin)->postJson('/api/v1/admin/projects', [...$data, 'full_name' => 'contribo-id/demo'])
            ->assertCreated()->assertJsonPath('data.is_active', false);

        // Daftar admin menampilkan maintainer yang sedang ditetapkan.
        $maintainer = User::factory()->onboarded()->create();
        $this->actingAs($admin)->putJson('/api/v1/admin/projects/demo/maintainers', ['logins' => [$maintainer->github_login]])->assertNoContent();
        $this->actingAs($admin)->getJson('/api/v1/admin/projects')
            ->assertOk()->assertJsonPath('data.0.maintainers.0.github_login', $maintainer->github_login);

        Queue::assertPushed(SyncProject::class);
        $this->assertDatabaseHas('project_tags', ['name' => 'react']);
    }

    public function test_verifikasi_testimoni_dan_badge(): void
    {
        config(['sanctum.stateful' => ['localhost:5173']]);
        $this->withHeader('Origin', 'http://localhost:5173');
        $this->withSession(['admin_password_authenticated' => true]);
        $project = Project::factory()->create();
        $mentor = User::factory()->onboarded()->create();
        $student = User::factory()->onboarded()->create(['github_login' => 'mhs']);
        $project->maintainers()->attach($mentor);
        $pr = PullRequest::create([
            'project_id' => $project->id, 'github_pr_id' => 1, 'number' => 1, 'author_github_id' => $student->github_id,
            'author_login' => 'mhs', 'author_user_id' => $student->id, 'title' => 'Fitur', 'state' => 'merged',
            'head_sha' => str_repeat('a', 40), 'opened_at' => now(), 'merged_at' => now(), 'github_updated_at' => now(),
        ]);
        $testimonial = ['project' => $project->slug, 'body' => 'Kerjanya rapi dan komunikatif.', 'is_recommendation' => true];

        $this->actingAs($mentor)->postJson('/api/v1/users/mhs/testimonials', $testimonial)->assertUnprocessable();
        $this->actingAs($student)->postJson("/api/v1/maintainer/pull-requests/{$pr->id}/verification", ['decision' => 'valid'])->assertForbidden();
        $this->actingAs($mentor)->postJson("/api/v1/maintainer/pull-requests/{$pr->id}/verification", ['decision' => 'valid'])
            ->assertOk()->assertJsonPath('data.verification_status', 'verified');
        $this->actingAs($mentor)->postJson('/api/v1/users/mhs/testimonials', $testimonial)->assertCreated();

        $this->getJson('/api/v1/users/mhs/portfolio')
            ->assertJsonCount(2, 'data.badges')
            ->assertJsonPath('data.user.id', $student->id)
            ->assertJsonPath('data.testimonials.0.mentor', $mentor->github_login)
            ->assertJsonPath('data.testimonials.0.id', $student->testimonials()->value('id'))
            ->assertJsonPath('data.testimonials.0.project_slug', $project->slug)
            ->assertJsonPath('data.contributions.0.project_slug', $project->slug)
            ->assertJsonPath('data.contributions.0.verified_by', $mentor->github_login);

        // Setelah dimoderasi, testimoni dan badge rekomendasi hilang dan tidak bisa dimunculkan lagi.
        $id = $student->testimonials()->value('id');
        $report = $this->actingAs($student)->postJson('/api/v1/reports', ['target_type' => 'testimonial', 'target_id' => $id, 'reason' => 'abuse'])->json('data.id');
        $this->actingAs(User::factory()->admin()->create())->patchJson("/api/v1/admin/reports/{$report}", ['action' => 'hide'])->assertOk();
        $this->actingAs($student)->patchJson("/api/v1/me/testimonials/{$id}", ['hidden' => false])->assertForbidden();
        $this->getJson('/api/v1/users/mhs/portfolio')->assertJsonCount(1, 'data.badges')->assertJsonCount(0, 'data.testimonials');
    }

    public function test_sinkronisasi_github_mengisi_issue_pr_dan_metrics(): void
    {
        $project = Project::factory()->create(['full_name' => 'contribo-id/demo', 'github_repo_id' => null]);
        $date = now()->subDay()->toIso8601ZuluString();
        $base = ['created_at' => $date, 'updated_at' => $date, 'user' => ['id' => 9, 'login' => 'a']];

        Http::fake([
            'api.github.com/repos/contribo-id/demo/pulls/*/files*' => Http::response([]),
            'api.github.com/repos/contribo-id/demo/issues*' => Http::response([
                [...$base, 'id' => 10, 'number' => 1, 'title' => 'Issue', 'state' => 'open', 'labels' => []],
                [...$base, 'id' => 11, 'number' => 2, 'title' => 'Ini PR', 'state' => 'closed', 'pull_request' => []],
            ]),
            'api.github.com/repos/contribo-id/demo/pulls*' => Http::response([
                [...$base, 'id' => 20, 'number' => 2, 'title' => 'PR', 'state' => 'closed', 'merged_at' => $date, 'head' => ['sha' => str_repeat('c', 40)]],
            ]),
            'api.github.com/repos/contribo-id/demo' => Http::response(['id' => 555]),
            'api.github.com/repos/contribo-id/demo/community/profile' => Http::response(['files' => ['contributing' => null]]),
        ]);

        app(GitHubSync::class)->sync($project);

        $this->assertSame(555, $project->fresh()->github_repo_id);
        $this->getJson("/api/v1/projects/{$project->slug}/metrics")
            ->assertJsonPath('data.open_issues', 1)
            ->assertJsonPath('data.merged_pull_requests', 1)
            ->assertJsonPath('data.contributors', 1)
            ->assertJsonPath('data.heatmap.0.count', 3);
    }

    public function test_modul_belajar_template_dan_health(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->getJson('/api/v1/learning/modules')->assertJsonCount(3, 'data');
        $this->actingAs(User::factory()->onboarded()->create())->putJson('/api/v1/me/learning/dasar-git')->assertNoContent();
        $this->getJson('/api/v1/me/learning')->assertJsonPath('data.0', 'dasar-git');
        $this->getJson('/api/v1/templates')->assertJsonCount(3, 'data');
        // Scheduler belum pernah berjalan di test, jadi health melaporkan gagal.
        $this->getJson('/api/v1/health')->assertStatus(503)->assertJsonPath('checks.database', 'ok');
    }

    public function test_tautan_contributing_mengikuti_keberadaan_file(): void
    {
        $project = Project::factory()->create(['full_name' => 'contribo-id/demo']);
        $url = 'https://github.com/contribo-id/demo/blob/main/CONTRIBUTING.md';

        Http::fake([
            'api.github.com/repos/contribo-id/demo/community/profile' => Http::sequence()
                ->push(['files' => ['contributing' => ['html_url' => $url]]])
                ->push(['files' => ['contributing' => null]]),
            'api.github.com/repos/contribo-id/demo/issues*' => Http::response([]),
            'api.github.com/repos/contribo-id/demo/pulls*' => Http::response([]),
            'api.github.com/repos/contribo-id/demo' => Http::response(['id' => 555]),
        ]);

        app(GitHubSync::class)->sync($project);
        $this->assertSame($url, $project->fresh()->contributing_url);

        // File dihapus dari repo: tautan ikut hilang.
        app(GitHubSync::class)->sync($project->fresh());
        $this->assertNull($project->fresh()->contributing_url);

        $project->update(['contributing_url' => 'https://contoh.id/panduan']);
        app(GitHubSync::class)->sync($project->fresh());
        $this->assertSame('https://contoh.id/panduan', $project->fresh()->contributing_url);
    }
}
