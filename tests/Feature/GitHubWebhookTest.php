<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\PullRequest;
use App\Models\User;
use App\Models\WebhookDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class GitHubWebhookTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.github_app.webhook_secret' => 'test-secret']);
        config(['services.github_app.installation_id' => 123]);
        // PR yang di-merge memicu pembacaan daftar file; jangan sampai menyentuh GitHub asli.
        Http::fake(['api.github.com/*' => Http::response([])]);
        $this->project = Project::factory()->create(['github_repo_id' => 999]);
    }

    private function send(array $payload, string $event = 'pull_request', ?string $guid = null, string $secret = 'test-secret'): TestResponse
    {
        $body = json_encode(['installation' => ['id' => 123], ...$payload, 'repository' => ['id' => 999, 'full_name' => $this->project->full_name]]);

        return $this->call('POST', '/api/v1/webhooks/github', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_GITHUB_EVENT' => $event,
            'HTTP_X_GITHUB_DELIVERY' => $guid ?? (string) Str::uuid(),
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret),
        ], $body);
    }

    private function pr(array $overrides = []): array
    {
        return [
            'id' => 5001, 'number' => 7, 'title' => 'Tambah validasi form', 'state' => 'open',
            'merged' => false, 'merged_at' => null, 'body' => 'Closes #3',
            'head' => ['sha' => str_repeat('a', 40)], 'user' => ['id' => 111, 'login' => 'mhs'],
            'additions' => 20, 'deletions' => 2,
            'created_at' => '2026-12-01T10:00:00Z', 'updated_at' => '2026-12-01T10:00:00Z',
            ...$overrides,
        ];
    }

    private function mergedPr(): array
    {
        return $this->pr(['state' => 'closed', 'merged' => true, 'merged_at' => '2026-12-01T12:00:00Z', 'updated_at' => '2026-12-01T12:00:00Z']);
    }

    public function test_siklus_opened_synchronize_merged(): void
    {
        $this->send(['action' => 'opened', 'pull_request' => $this->pr()])->assertStatus(202);
        $this->send(['action' => 'synchronize', 'pull_request' => $this->pr(['head' => ['sha' => str_repeat('b', 40)], 'updated_at' => '2026-12-01T11:00:00Z'])]);
        $this->assertSame(str_repeat('b', 40), PullRequest::sole()->head_sha);

        $this->send(['action' => 'closed', 'pull_request' => $this->mergedPr()])->assertStatus(202);

        $pr = PullRequest::sole();
        $this->assertSame('merged', $pr->state);
        $this->assertSame('pending', $pr->verification_status);
        $this->assertSame(3, $pr->linked_issue_number);
    }

    public function test_closed_tanpa_merge_lalu_reopened(): void
    {
        $this->send(['action' => 'closed', 'pull_request' => $this->pr(['state' => 'closed'])]);
        $this->assertSame('closed', PullRequest::sole()->state);

        $this->send(['action' => 'reopened', 'pull_request' => $this->pr(['updated_at' => '2026-12-01T11:00:00Z'])]);
        $this->assertSame('open', PullRequest::sole()->state);
    }

    public function test_replay_delivery_tidak_digandakan(): void
    {
        $guid = (string) Str::uuid();

        $this->send(['action' => 'opened', 'pull_request' => $this->pr()], guid: $guid)->assertStatus(202);
        $this->send(['action' => 'opened', 'pull_request' => $this->pr()], guid: $guid)->assertOk();

        $this->assertSame(1, WebhookDelivery::count());
        $this->assertSame(1, PullRequest::count());
    }

    public function test_delivery_yang_gagal_diproses_ulang(): void
    {
        $guid = (string) Str::uuid();
        $this->send(['action' => 'opened', 'pull_request' => $this->pr()], guid: $guid);
        WebhookDelivery::query()->update(['status' => 'failed']);

        $this->send(['action' => 'opened', 'pull_request' => $this->pr()], guid: $guid)->assertStatus(202);

        $this->assertSame('processed', WebhookDelivery::sole()->status);
    }

    public function test_event_usang_tidak_memundurkan_status_merged(): void
    {
        $this->send(['action' => 'closed', 'pull_request' => $this->mergedPr()]);
        $this->send(['action' => 'opened', 'pull_request' => $this->pr()]);

        $this->assertSame('merged', PullRequest::sole()->state);
    }

    public function test_signature_palsu_dan_payload_besar_ditolak(): void
    {
        $this->send(['action' => 'opened', 'pull_request' => $this->pr()], secret: 'salah')->assertUnauthorized();
        $this->send(['action' => 'opened', 'filler' => str_repeat('x', 1_100_000)])->assertStatus(413);

        $this->assertSame(0, WebhookDelivery::count());
    }

    public function test_label_valid_hanya_sah_dari_maintainer(): void
    {
        $author = User::factory()->onboarded()->create(['github_id' => 111]);
        $stranger = User::factory()->onboarded()->create();
        $maintainer = User::factory()->onboarded()->create();
        $this->project->maintainers()->attach($maintainer);
        $this->send(['action' => 'closed', 'pull_request' => $this->mergedPr()]);

        $label = fn (User $sender, string $action = 'labeled') => $this->send([
            'action' => $action,
            'label' => ['name' => 'contribo:valid'],
            'sender' => ['id' => $sender->github_id, 'login' => $sender->github_login],
            'pull_request' => $this->mergedPr(),
        ]);

        $label($stranger);
        $label($author);
        $this->assertSame('pending', PullRequest::sole()->verification_status);

        $label($maintainer);
        $this->assertSame('verified', PullRequest::sole()->verification_status);
        $this->assertSame(['first-contribution'], $author->badges()->pluck('badge')->all());

        $label($maintainer, 'unlabeled');
        $this->assertSame('pending', PullRequest::sole()->verification_status);
        $this->assertSame(0, $author->badges()->count());
    }

    public function test_status_review_mengikuti_yang_terbaru_dan_bisa_dibatalkan(): void
    {
        $author = User::factory()->onboarded()->create(['github_id' => 111]);
        $review = fn (int $id, string $state, string $at, string $action = 'submitted') => $this->send([
            'action' => $action,
            'pull_request' => $this->pr(),
            'review' => ['id' => $id, 'state' => $state, 'submitted_at' => $at, 'user' => ['id' => 222, 'login' => 'mentor']],
        ], 'pull_request_review')->assertStatus(202);

        // Tiba terbalik: approved (lebih baru) datang lebih dulu.
        $review(2, 'approved', '2026-12-02T10:00:00Z');
        $review(1, 'changes_requested', '2026-12-01T11:00:00Z');
        $this->assertSame('approved', PullRequest::sole()->review_state);

        $review(2, 'dismissed', '2026-12-02T10:00:00Z', 'dismissed');
        $this->assertSame('none', PullRequest::sole()->review_state);
        $this->assertSame(2, $author->notifications()->count());
    }

    public function test_issue_baru_memberi_tahu_follower_dan_yang_disebut(): void
    {
        $follower = User::factory()->onboarded()->create();
        $mentioned = User::factory()->onboarded()->create(['github_login' => 'budi']);
        $this->project->followers()->attach($follower);

        $this->send(['action' => 'opened', 'issue' => [
            'id' => 77, 'number' => 3, 'title' => 'Perbaiki tombol', 'state' => 'open',
            'body' => 'Tolong cek @budi, jangan email x@contoh.com',
            'labels' => [['name' => 'good first issue']], 'user' => ['id' => 5, 'login' => 'z'],
            'created_at' => '2026-12-01T10:00:00Z', 'updated_at' => '2026-12-01T10:00:00Z',
        ]], 'issues')->assertStatus(202);

        $this->assertDatabaseHas('issues', ['number' => 3, 'is_good_first' => true, 'difficulty' => 'beginner']);
        $this->assertSame('good_first_issue', $follower->notifications()->sole()->data['type']);
        $this->assertSame('mention', $mentioned->notifications()->sole()->data['type']);
        // Teks body tidak disimpan.
        $this->assertStringNotContainsString('Tolong cek', json_encode(WebhookDelivery::sole()->payload));
    }

    public function test_issue_yang_dihapus_hilang_dari_katalog(): void
    {
        $issue = ['id' => 77, 'number' => 3, 'title' => 'Sementara', 'state' => 'open', 'created_at' => '2026-12-01T10:00:00Z', 'updated_at' => '2026-12-01T10:00:00Z'];

        $this->send(['action' => 'opened', 'issue' => $issue], 'issues');
        $this->send(['action' => 'deleted', 'issue' => $issue], 'issues');

        $this->assertDatabaseCount('issues', 0);
    }

    public function test_repo_tak_terdaftar_diabaikan(): void
    {
        $this->project->delete();

        $this->send(['action' => 'opened', 'pull_request' => $this->pr()])->assertStatus(202);

        $this->assertSame('ignored', WebhookDelivery::sole()->status);
    }

    public function test_event_dari_installation_lain_diabaikan(): void
    {
        $this->send([
            'installation' => ['id' => 456],
            'action' => 'opened',
            'pull_request' => $this->pr(),
        ])->assertStatus(202);

        $this->assertSame(0, PullRequest::count());
        $this->assertSame('ignored', WebhookDelivery::sole()->status);
    }
}
