<?php

namespace Tests\Feature;

use App\Jobs\SyncProject;
use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_daftar_project_bisa_difilter_dan_dicari(): void
    {
        $match = Project::factory()->create(['title' => 'Kasir Kampus', 'category' => 'tools']);
        $match->tags()->create(['name' => 'laravel']);
        Issue::factory()->for($match)->create(['is_good_first' => true]);
        Project::factory()->create(['category' => 'web']);
        Project::factory()->create(['is_active' => false, 'category' => 'tools']);

        $this->getJson('/api/v1/projects?category=tools&tags[]=Laravel&good_first_issue=1&q=kasir')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.tech_stack.0', 'laravel')
            ->assertJsonPath('data.0.good_first_issue_count', 1)
            ->assertJsonPath('data.0.links.contributing', null);
    }

    public function test_detail_project_memuat_panduan_dan_mentor(): void
    {
        $project = Project::factory()->create(['chat_platform' => 'discord', 'chat_url' => 'https://discord.gg/x']);
        $project->maintainers()->attach(User::factory()->create(), ['office_hours' => 'Sabtu 10.00']);

        $this->getJson("/api/v1/projects/{$project->slug}")
            ->assertOk()
            ->assertJsonCount(5, 'data.contribution_steps')
            ->assertJsonPath('data.chat.platform', 'discord')
            ->assertJsonPath('data.maintainers.0.office_hours', 'Sabtu 10.00');
    }

    public function test_user_membuat_project_dan_repo_dibuat_otomatis_di_akun_github_user(): void
    {
        Queue::fake();
        Http::fake([
            'api.github.com/user/repos' => Http::response(['id' => 99, 'full_name' => 'ani/herbal-app'], 201),
            'api.github.com/repos/ani/herbal-app/contents/README.md' => Http::response(['content' => []], 201),
            'api.github.com/repos/ani/herbal-app' => Http::response(['id' => 99], 200),
        ]);
        $payload = ['title' => 'Herbal App', 'summary' => 'Aplikasi tanaman herbal.', 'category' => 'web', 'difficulty' => 'beginner', 'tech_stack' => ['React']];
        $user = User::factory()->onboarded()->create(['github_login' => 'ani']);

        $this->postJson('/api/v1/projects', $payload)->assertUnauthorized();

        // Belum memberi izin membuat repo: diminta login GitHub ulang.
        $this->actingAs($user)->postJson('/api/v1/projects', $payload)->assertStatus(409)->assertJsonPath('code', 'github_reauth_required');

        $user->forceFill(['github_token' => 'gho_test'])->save();
        $this->actingAs($user)->postJson('/api/v1/projects', $payload)
            ->assertCreated()
            ->assertJsonPath('data.full_name', 'ani/herbal-app')
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.repo_exists', true)
            ->assertJsonPath('data.readme_written', true);

        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request->url() === 'https://api.github.com/user/repos'
            && $request['name'] === 'herbal-app' && $request['description'] === 'Aplikasi tanaman herbal.' && $request['private'] === false);
        Http::assertSent(fn ($request) => $request->method() === 'PUT' && str_ends_with($request->url(), '/contents/README.md')
            && str_contains(base64_decode($request['content']), "# Herbal App\n\nAplikasi tanaman herbal."));

        $project = Project::firstWhere('full_name', 'ani/herbal-app');
        $this->assertTrue($project->maintainers()->whereKey($user->id)->exists());
        Queue::assertPushed(SyncProject::class);
        $this->getJson('/api/v1/projects/herbal-app')->assertNotFound();

        // Nama yang sama tidak bisa didaftarkan dua kali.
        $this->actingAs($user)->postJson('/api/v1/projects', $payload)->assertUnprocessable();
        // User biasa tetap tidak bisa memakai jalur admin.
        $this->actingAs($user)->postJson('/api/v1/admin/projects', ['full_name' => 'contribo-id/lain', ...$payload])->assertForbidden();
    }

    public function test_repo_dengan_nama_sama_di_github_ditolak_dan_token_kedaluwarsa_diminta_ulang(): void
    {
        Queue::fake();
        $payload = ['title' => 'Herbal App', 'summary' => 'Ringkasan.', 'category' => 'web', 'difficulty' => 'beginner'];
        $user = User::factory()->onboarded()->create(['github_login' => 'ani']);
        $user->forceFill(['github_token' => 'gho_test'])->save();

        Http::fake(['api.github.com/user/repos' => Http::sequence()
            ->push(['message' => 'name already exists'], 422)
            ->push(['message' => 'Bad credentials'], 401)]);
        $this->actingAs($user)->postJson('/api/v1/projects', $payload)->assertUnprocessable()->assertJsonValidationErrors('title');

        $this->actingAs($user)->postJson('/api/v1/projects', $payload)->assertStatus(409)->assertJsonPath('code', 'github_reauth_required');
        $this->assertNull($user->fresh()->github_token);
        $this->assertDatabaseCount('projects', 0);
    }

    public function test_tombol_cek_repo_hanya_untuk_maintainer(): void
    {
        Queue::fake();
        Http::fake(['api.github.com/repos/ani/herbal-app' => Http::response(['id' => 99], 200)]);
        $owner = User::factory()->onboarded()->create();
        $project = Project::factory()->create(['full_name' => 'ani/herbal-app', 'slug' => 'herbal-app', 'is_active' => false]);
        $project->maintainers()->attach($owner->id);

        $this->actingAs(User::factory()->onboarded()->create())->postJson('/api/v1/projects/herbal-app/check-repo')->assertForbidden();
        $this->actingAs($owner)->postJson('/api/v1/projects/herbal-app/check-repo')
            ->assertOk()->assertJsonPath('data.repo_exists', true)->assertJsonPath('data.app_installed', false);
    }

    public function test_project_nonaktif_tidak_terlihat(): void
    {
        $project = Project::factory()->create(['is_active' => false]);

        $this->getJson("/api/v1/projects/{$project->slug}")->assertNotFound()->assertJsonPath('code', 'not_found');
    }

    public function test_satu_issue_hanya_bisa_diklaim_satu_orang(): void
    {
        $issue = Issue::factory()->create();

        $this->actingAs(User::factory()->onboarded()->create())
            ->postJson("/api/v1/issues/{$issue->id}/claim")->assertCreated();
        $this->actingAs(User::factory()->onboarded()->create())
            ->postJson("/api/v1/issues/{$issue->id}/claim")->assertStatus(409)->assertJsonPath('code', 'issue_already_claimed');
    }

    public function test_klaim_dibatasi_dua_dan_butuh_onboarding(): void
    {
        $user = User::factory()->onboarded()->create();
        [$a, $b, $c] = Issue::factory()->count(3)->create();

        $this->actingAs($user)->postJson("/api/v1/issues/{$a->id}/claim")->assertCreated();
        $this->actingAs($user)->postJson("/api/v1/issues/{$b->id}/claim")->assertCreated();
        $this->actingAs($user)->postJson("/api/v1/issues/{$c->id}/claim")->assertJsonPath('code', 'claim_limit_reached');

        $this->actingAs(User::factory()->create())
            ->postJson("/api/v1/issues/{$c->id}/claim")->assertForbidden()->assertJsonPath('code', 'consent_required');
    }

    public function test_follow_dan_checklist(): void
    {
        $user = User::factory()->onboarded()->create();
        $project = Project::factory()->create();

        $this->actingAs($user)->putJson("/api/v1/projects/{$project->slug}/follow")->assertNoContent();
        $this->actingAs($user)->getJson("/api/v1/projects/{$project->slug}")->assertJsonPath('data.is_following', true);
        $this->actingAs($user)->putJson("/api/v1/projects/{$project->slug}/checklist", ['completed_steps' => [0, 1]])->assertOk();
        $this->actingAs($user)->getJson("/api/v1/projects/{$project->slug}/checklist")
            ->assertJsonPath('data.1.done', true)->assertJsonPath('data.2.done', false);
    }
}
