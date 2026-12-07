<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\PullRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as GitHubUser;
use Tests\TestCase;

class AccountTest extends TestCase
{
    use RefreshDatabase;

    private function pullRequest(array $attributes = []): PullRequest
    {
        return PullRequest::create([
            'project_id' => Project::factory()->create()->id, 'github_pr_id' => 1, 'number' => 1,
            'author_github_id' => 4242, 'author_login' => 'mhs', 'title' => 'PR lama', 'state' => 'merged',
            'head_sha' => str_repeat('a', 40), 'opened_at' => now(), 'merged_at' => now(), 'github_updated_at' => now(),
            ...$attributes,
        ]);
    }

    public function test_login_github_membuat_akun_dan_menautkan_pr_lama(): void
    {
        $this->pullRequest();
        $github = (new GitHubUser)->map(['id' => 4242, 'nickname' => 'mhs', 'name' => 'Mahasiswa', 'email' => 'mhs@example.com', 'avatar' => null]);
        Socialite::shouldReceive('driver->user')->andReturn($github);

        $this->get('/auth/github/callback?code=x')->assertRedirect(config('contribo.frontend_url').'/auth/callback?status=ok');

        $user = User::sole();
        $this->assertAuthenticatedAs($user);
        $this->assertSame($user->id, PullRequest::sole()->author_user_id);
    }

    public function test_login_dibatalkan_kembali_ke_frontend(): void
    {
        $this->get('/auth/github/callback?error=access_denied')
            ->assertRedirect(config('contribo.frontend_url').'/auth/callback?status=error&reason=denied');
        $this->assertGuest();
    }

    public function test_onboarding_dan_validasi(): void
    {
        $user = User::factory()->create();

        $this->getJson('/api/v1/me')->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
        $this->actingAs($user)->patchJson('/api/v1/me', ['areas' => ['memasak']])->assertUnprocessable()->assertJsonPath('code', 'validation_failed');
        $this->actingAs($user)->patchJson('/api/v1/me', ['consent' => true, 'areas' => ['web'], 'cv_url' => 'https://example.com/cv', 'role' => 'admin'])
            ->assertOk()->assertJsonPath('data.onboarded', true)->assertJsonPath('data.role', 'contributor');
    }

    public function test_portofolio_hanya_menampilkan_yang_terverifikasi_dan_tidak_disembunyikan(): void
    {
        $user = User::factory()->onboarded()->create(['github_login' => 'mhs']);
        $pr = $this->pullRequest(['author_user_id' => $user->id, 'verification_status' => 'verified']);

        $this->getJson('/api/v1/users/mhs/portfolio')->assertOk()
            ->assertJsonPath('data.summary.verified_count', 1)->assertJsonMissingPath('data.user.email');

        $this->actingAs(User::factory()->create())->patchJson("/api/v1/me/pull-requests/{$pr->id}", ['hidden' => true])->assertNotFound();
        $this->actingAs($user)->patchJson("/api/v1/me/pull-requests/{$pr->id}", ['hidden' => true])->assertOk();
        $this->getJson('/api/v1/users/mhs/portfolio')->assertJsonPath('data.summary.verified_count', 0);

        $this->actingAs($user)->patchJson('/api/v1/me', ['profile_public' => false]);
        $this->getJson('/api/v1/users/mhs/portfolio')->assertNotFound();
    }

    public function test_data_profil_github_diambil_lewat_api(): void
    {
        Http::fake(['api.github.com/users/*' => Http::response(['login' => 'mhs', 'public_repos' => 4, 'email' => 'rahasia@example.com'])]);

        $this->actingAs(User::factory()->create(['github_login' => 'mhs']))->getJson('/api/v1/me/github')
            ->assertOk()->assertJsonPath('data.public_repos', 4)->assertJsonMissingPath('data.email');
    }

    public function test_hapus_akun(): void
    {
        $user = User::factory()->create(['github_login' => 'mhs']);
        $pr = $this->pullRequest(['author_user_id' => $user->id]);

        $this->actingAs($user)->deleteJson('/api/v1/me', ['confirm_login' => 'orang-lain'])->assertUnprocessable();
        $this->actingAs($user)->deleteJson('/api/v1/me', ['confirm_login' => 'mhs'])->assertNoContent();

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        $this->assertNull($pr->fresh()->author_user_id);
    }

    public function test_akun_disuspend_ditolak(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['suspended_at' => now()])->save();

        $this->actingAs($user)->getJson('/api/v1/me')->assertForbidden()->assertJsonPath('code', 'account_suspended');
    }
}
