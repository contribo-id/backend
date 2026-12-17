<?php

namespace Tests\Feature;

use App\Exceptions\RateBudgetExceeded;
use App\Jobs\AnalyzePullRequest;
use App\Models\Activity;
use App\Models\EmailLog;
use App\Models\Issue;
use App\Models\IssueClaim;
use App\Models\Project;
use App\Models\PullRequest;
use App\Models\User;
use App\Services\GitHub\GitHubClient;
use App\Services\GitHub\WebhookRedelivery;
use App\Services\Ops\QuotaCheck;
use App\Services\Portfolio\VerificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DocumentedFeaturesTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_bisa_memantau_ringkasan_dan_daftar_pengguna(): void
    {
        $user = User::factory()->onboarded()->create(['role' => 'user']);
        $admin = User::factory()->admin()->create();
        config(['sanctum.stateful' => ['localhost:5173']]);
        $this->withHeader('Origin', 'http://localhost:5173');
        $this->withSession(['admin_password_authenticated' => true]);

        $this->actingAs($admin)->getJson('/api/v1/admin/users')
            ->assertOk()
            ->assertJsonPath('data.0.role', 'admin')
            ->assertJsonPath('data.1.role', 'user')
            ->assertJsonMissingPath('data.0.email');

        $this->actingAs($user)->getJson('/api/v1/admin/users')->assertForbidden();
    }

    public function test_dashboard_admin_menghitung_user_project_berjalan_dan_keaktifan(): void
    {
        $student = User::factory()->onboarded()->create(['role' => 'user']);
        User::factory()->create(['role' => 'user', 'created_at' => now()->subDays(90)]);
        $admin = User::factory()->admin()->create();

        $running = Project::factory()->create(['title' => 'Aplikasi Berjalan']);
        Project::factory()->create(['is_active' => false]);
        $issue = Issue::factory()->create(['project_id' => $running->id]);
        IssueClaim::create(['issue_id' => $issue->id, 'user_id' => $student->id, 'status' => 'active', 'expires_at' => now()->addDays(7)]);
        $this->pullRequest($running, ['state' => 'merged', 'merged_at' => now()->subDays(2), 'author_user_id' => $student->id]);
        Activity::create(['dedupe_key' => 'a1', 'project_id' => $running->id, 'actor_github_id' => 555, 'type' => 'pr_merged', 'occurred_at' => now()->subDay()]);

        config(['sanctum.stateful' => ['localhost:5173']]);
        $this->withHeader('Origin', 'http://localhost:5173');
        $this->withSession(['admin_password_authenticated' => true]);

        $this->actingAs($admin)->getJson('/api/v1/admin/dashboard')
            ->assertOk()
            ->assertJsonPath('data.users.total', 3)
            ->assertJsonPath('data.users.regular', 2)
            ->assertJsonPath('data.users.admins', 1)
            ->assertJsonPath('data.users.new_30_days', 2)
            ->assertJsonPath('data.users.active_30_days', 1)
            ->assertJsonPath('data.projects.total', 2)
            ->assertJsonPath('data.projects.running', 1)
            ->assertJsonPath('data.projects.inactive', 1)
            ->assertJsonPath('data.projects.with_activity_30_days', 1)
            ->assertJsonPath('data.activity.open_issues', 1)
            ->assertJsonPath('data.activity.merged_pull_requests_30_days', 1)
            ->assertJsonPath('data.activity.active_claims', 1)
            ->assertJsonPath('data.running_projects.0.title', 'Aplikasi Berjalan')
            ->assertJsonPath('data.running_projects.0.activities_30_days', 1)
            ->assertJsonCount(1, 'data.activity.heatmap');

        $this->actingAs($student)->getJson('/api/v1/admin/dashboard')->assertForbidden();
    }

    private function pullRequest(Project $project, array $overrides = []): PullRequest
    {
        static $number = 0;
        $number++;

        return PullRequest::create([
            'project_id' => $project->id, 'github_pr_id' => 9000 + $number, 'number' => $number,
            'author_github_id' => 555, 'author_login' => 'penulis', 'title' => "PR {$number}",
            'state' => 'open', 'head_sha' => str_repeat('a', 40),
            'opened_at' => now()->subDays(3), 'github_updated_at' => now(),
            ...$overrides,
        ]);
    }

    public function test_project_nonaktif_tidak_bisa_memverifikasi(): void
    {
        config(['sanctum.stateful' => ['localhost:5173']]);
        $project = Project::factory()->create(['is_active' => false]);
        $maintainer = User::factory()->onboarded()->create();
        $pr = $this->pullRequest($project, ['state' => 'merged', 'merged_at' => now(), 'valid_by' => $maintainer->id]);

        app(VerificationService::class)->refresh($pr);
        $this->assertSame('pending', $pr->fresh()->verification_status);

        $this->withHeader('Origin', 'http://localhost:5173')
            ->withSession(['admin_password_authenticated' => true])
            ->actingAs(User::factory()->admin()->create())
            ->patchJson("/api/v1/admin/projects/{$project->slug}", ['is_active' => true])->assertOk();
        $this->assertSame('verified', $pr->fresh()->verification_status);
    }

    public function test_rekomendasi_mengikuti_bidang_dan_level(): void
    {
        $web = Project::factory()->create(['category' => 'web']);
        $devops = Project::factory()->create(['category' => 'devops']);
        $user = User::factory()->onboarded()->create(['areas' => ['web'], 'level' => 'beginner']);

        $match = Issue::factory()->create(['project_id' => $web->id, 'difficulty' => 'intermediate']);
        $byLabel = Issue::factory()->create(['project_id' => $devops->id, 'difficulty' => 'beginner', 'area' => 'web']);
        Issue::factory()->create(['project_id' => $web->id, 'difficulty' => 'advanced']);
        Issue::factory()->create(['project_id' => $web->id, 'difficulty' => 'beginner', 'state' => 'closed']);
        Issue::factory()->create(['project_id' => $devops->id, 'difficulty' => 'beginner']);
        $claimed = Issue::factory()->create(['project_id' => $web->id, 'difficulty' => 'beginner']);
        IssueClaim::create(['issue_id' => $claimed->id, 'user_id' => User::factory()->create()->id, 'expires_at' => now()->addWeek()]);

        $ids = $this->actingAs($user)->getJson('/api/v1/me/recommended-issues')->assertOk()->json('data.*.id');

        $this->assertEqualsCanonicalizing([$match->id, $byLabel->id], $ids);
    }

    public function test_kuota_github_dihemat_bertahap(): void
    {
        Http::fake(['api.github.com/*' => Http::response([], 200, ['x-ratelimit-remaining' => '900', 'x-ratelimit-limit' => '5000'])]);
        $client = app(GitHubClient::class);
        $client->get('/repos/a/b');

        $client->get('/repos/a/c');
        $this->expectException(RateBudgetExceeded::class);
        $client->get('/repos/a/d', critical: false);
    }

    public function test_pr_yang_dimerge_dianalisis_dan_pola_berulang_ditandai(): void
    {
        Http::fake(['api.github.com/*' => Http::response([['filename' => 'README.md', 'patch' => "@@ -1 +1 @@\n-Demo  App\n+Demo App"]])]);
        $project = Project::factory()->create();

        $flags = collect(range(1, 3))->map(function () use ($project) {
            $pr = $this->pullRequest($project, ['state' => 'merged', 'merged_at' => now()]);
            AnalyzePullRequest::dispatchSync($pr->id);

            return $pr->fresh()->quality_flags;
        });

        $this->assertContains('whitespace_only', $flags[0]);
        $this->assertNotContains('duplicate_pattern', $flags[1]);
        $this->assertContains('duplicate_pattern', $flags[2]);
    }

    public function test_pengingat_klaim_sekali_dan_tunduk_pada_kuota(): void
    {
        $user = User::factory()->onboarded()->create();
        $claim = IssueClaim::create(['issue_id' => Issue::factory()->create()->id, 'user_id' => $user->id, 'expires_at' => now()->addDay()]);

        config(['mail.hourly_cap' => 0]);
        $this->artisan('mail:claim-reminders')->assertSuccessful();
        $this->assertNull($claim->fresh()->reminded_at);

        config(['mail.hourly_cap' => 40]);
        $this->artisan('mail:claim-reminders');
        $this->artisan('mail:claim-reminders');

        $this->assertNotNull($claim->fresh()->reminded_at);
        $this->assertSame(1, EmailLog::where('type', 'claim_reminder')->count());
        $this->assertSame(1, $user->notifications()->count());
    }

    public function test_digest_maintainer_sekali_sehari(): void
    {
        $project = Project::factory()->create();
        $project->maintainers()->attach(User::factory()->onboarded()->create());
        $this->pullRequest($project);

        $this->artisan('mail:maintainer-digest');
        $this->artisan('mail:maintainer-digest');

        $this->assertSame(1, EmailLog::where('type', 'maintainer_digest')->count());
    }

    public function test_snapshot_metrik_tidak_menggandakan_baris(): void
    {
        User::factory()->onboarded()->create();

        $this->artisan('metrics:snapshot')->assertSuccessful();
        $rows = DB::table('metric_snapshots')->count();
        $this->artisan('metrics:snapshot')->assertSuccessful();

        $this->assertSame($rows, DB::table('metric_snapshots')->count());
        $this->assertEquals(1, DB::table('metric_snapshots')->where('metric', 'registered_users')->value('value'));
    }

    public function test_webhook_gagal_diminta_ulang_paling_banyak_tiga_kali(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($key, $pem);
        $path = tempnam(sys_get_temp_dir(), 'key');
        file_put_contents($path, $pem);
        config(['services.github_app.app_id' => '1', 'services.github_app.private_key_path' => $path]);

        $delivery = fn (int $id, string $guid, int $status) => ['id' => $id, 'guid' => $guid, 'status_code' => $status, 'delivered_at' => now()->toIso8601ZuluString()];
        Http::fake([
            'api.github.com/app/hook/deliveries/*' => Http::response([], 202),
            'api.github.com/app/hook/deliveries*' => Http::response([
                $delivery(1, 'gagal', 500),
                $delivery(2, 'sudah-pulih', 500), $delivery(3, 'sudah-pulih', 202),
                $delivery(4, 'menyerah', 500), $delivery(5, 'menyerah', 500), $delivery(6, 'menyerah', 500), $delivery(7, 'menyerah', 500),
            ]),
        ]);

        $this->assertSame(1, app(WebhookRedelivery::class)->run());
        unlink($path);
    }

    public function test_log_tertua_dihapus_saat_melebihi_batas(): void
    {
        $directory = sys_get_temp_dir().'/contribo-logs-'.uniqid();
        File::makeDirectory($directory);
        File::put("{$directory}/lama.log", str_repeat('a', 60));
        touch("{$directory}/lama.log", time() - 3600);
        File::put("{$directory}/baru.log", str_repeat('b', 60));

        app(QuotaCheck::class)->trimLogs($directory, 100);

        $this->assertFileDoesNotExist("{$directory}/lama.log");
        $this->assertFileExists("{$directory}/baru.log");
        File::deleteDirectory($directory);
    }

    public function test_swagger_terbuka_untuk_publik(): void
    {
        $this->get('/docs')->assertOk()->assertSee('swagger-ui');
        $this->get('/docs/openapi.yaml')->assertOk();
    }

    public function test_header_keamanan(): void
    {
        $this->getJson('/api/v1/filters')->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeaderMissing('Strict-Transport-Security');
        $this->getJson('https://api.contribo.id/api/v1/filters')->assertHeader('Strict-Transport-Security');
    }
}
