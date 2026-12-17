<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\PullRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Hash;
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

    public function test_callback_oauth_mengembalikan_user_ke_frontend_local(): void
    {
        $this->withSession(['contribo.oauth.frontend_url' => 'http://localhost:5173'])
            ->get('/auth/github/callback?error=access_denied')
            ->assertRedirect('http://localhost:5173/auth/callback?status=error&reason=denied');

        $this->assertSame('none', config('session.same_site'));
    }

    public function test_redirect_oauth_menerima_frontend_local_yang_diizinkan(): void
    {
        config([
            'contribo.frontend_url' => 'https://contribo.id',
            'contribo.frontend_redirect_urls' => ['https://contribo.id', 'http://localhost:5173'],
        ]);
        $provider = \Mockery::mock();
        $provider->shouldReceive('scopes')->once()->with(['read:user', 'user:email', 'public_repo'])->andReturnSelf();
        $provider->shouldReceive('redirect')->once()->andReturn(redirect('https://github.com/login/oauth/authorize'));
        Socialite::shouldReceive('driver')->once()->with('github')->andReturn($provider);

        $this->get('/auth/github/redirect?frontend_url=http%3A%2F%2Flocalhost%3A5173')
            ->assertRedirect('https://github.com/login/oauth/authorize')
            ->assertSessionHas('contribo.oauth.frontend_url', 'http://localhost:5173');
    }

    public function test_redirect_oauth_menolak_frontend_di_luar_allowlist(): void
    {
        config([
            'contribo.frontend_url' => 'https://contribo.id',
            'contribo.frontend_redirect_urls' => ['https://contribo.id', 'http://localhost:5173'],
        ]);
        $provider = \Mockery::mock();
        $provider->shouldReceive('scopes')->once()->with(['read:user', 'user:email', 'public_repo'])->andReturnSelf();
        $provider->shouldReceive('redirect')->once()->andReturn(redirect('https://github.com/login/oauth/authorize'));
        Socialite::shouldReceive('driver')->once()->with('github')->andReturn($provider);

        $this->get('/auth/github/redirect?frontend_url=https%3A%2F%2Fevil.example')
            ->assertRedirect('https://github.com/login/oauth/authorize')
            ->assertSessionHas('contribo.oauth.frontend_url', 'https://contribo.id');
    }

    public function test_csrf_token_endpoint_hanya_terbuka_untuk_frontend_local_stateful(): void
    {
        $this->getJson('/api/v1/csrf-token')->assertNotFound();

        $response = $this->withHeader('Origin', 'http://localhost:5173')
            ->getJson('/api/v1/csrf-token')
            ->assertOk()
            ->assertJsonStructure(['token']);

        $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));
        $this->assertContains('localhost:5173', config('sanctum.stateful'));
        $this->assertContains('http://localhost:5173', config('cors.allowed_origins'));

        $sessionCookie = collect($response->headers->getCookies())
            ->first(fn ($cookie) => $cookie->getName() === config('session.cookie'));

        $this->assertNotNull($sessionCookie);
        $this->assertSame('none', $sessionCookie->getSameSite());
    }

    public function test_admin_bisa_login_dengan_email_dan_password(): void
    {
        $admin = User::factory()->admin()->create(['email' => 'Admin@Contribo.test']);
        $admin->forceFill(['password' => Hash::make('kata sandi admin aman')])->save();
        config(['sanctum.stateful' => ['localhost:5173']]);
        $this->withHeader('Origin', 'http://localhost:5173');

        $this->postJson('/api/v1/admin/login', [
            'email' => 'admin@contribo.test',
            'password' => 'kata sandi admin aman',
        ])->assertNoContent();

        $this->assertAuthenticatedAs($admin);
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.role', 'admin');
    }

    public function test_admin_tanpa_akun_github_bisa_login_dan_membuka_dashboard(): void
    {
        $admin = User::factory()->admin()->create(['github_id' => null, 'github_login' => null, 'email' => 'owner@contribo.test']);
        $admin->forceFill(['password' => Hash::make('kata sandi admin aman')])->save();
        config(['sanctum.stateful' => ['localhost:5173']]);
        $this->withHeader('Origin', 'http://localhost:5173');

        $this->postJson('/api/v1/admin/login', [
            'email' => 'owner@contribo.test',
            'password' => 'kata sandi admin aman',
        ])->assertNoContent();

        $this->getJson('/api/v1/admin/dashboard')
            ->assertOk()
            ->assertJsonPath('data.users.admins', 1);
    }

    public function test_admin_dapat_dibuat_lewat_perintah_artisan_dengan_email(): void
    {
        $this->artisan('contribo:create-admin owner@contribo.test --name=Pemilik')
            ->expectsQuestion('Password admin (minimal 12 karakter)', 'kata sandi admin aman')
            ->expectsQuestion('Ulangi password', 'kata sandi admin aman')
            ->assertSuccessful();

        $admin = User::where('email', 'owner@contribo.test')->sole();
        $this->assertSame('admin', $admin->role);
        $this->assertNull($admin->github_id);
        $this->assertTrue(Hash::check('kata sandi admin aman', $admin->password));
    }

    public function test_login_admin_membutuhkan_request_spa_stateful(): void
    {
        $admin = User::factory()->admin()->create();
        $admin->forceFill(['password' => Hash::make('kata sandi admin aman')])->save();

        $this->postJson('/api/v1/admin/login', [
            'email' => $admin->email,
            'password' => 'kata sandi admin aman',
        ])->assertStatus(419);
        $this->assertGuest();
    }

    public function test_login_password_admin_menolak_user_password_salah_dan_sesi_github_admin(): void
    {
        config(['sanctum.stateful' => ['localhost:5173']]);
        $this->withHeader('Origin', 'http://localhost:5173');
        $user = User::factory()->create();
        $user->forceFill(['password' => Hash::make('kata sandi admin aman')])->save();

        $this->postJson('/api/v1/admin/login', [
            'email' => $user->email,
            'password' => 'kata sandi admin aman',
        ])->assertUnauthorized()->assertJsonPath('message', 'Email atau password admin salah.');
        $this->assertGuest();

        $admin = User::factory()->admin()->create();
        $admin->forceFill(['password' => Hash::make('kata sandi admin aman')])->save();

        $this->postJson('/api/v1/admin/login', [
            'email' => $admin->email,
            'password' => 'password salah',
        ])->assertUnauthorized()->assertJsonPath('message', 'Email atau password admin salah.');

        $this->actingAs($admin)->getJson('/api/v1/admin/dashboard')
            ->assertForbidden()->assertJsonPath('code', 'admin_password_required');
    }

    public function test_admin_suspensi_tidak_bisa_login_dengan_password(): void
    {
        config(['sanctum.stateful' => ['localhost:5173']]);
        $this->withHeader('Origin', 'http://localhost:5173');
        $admin = User::factory()->admin()->create();
        $admin->forceFill(['password' => Hash::make('kata sandi admin aman'), 'suspended_at' => now()])->save();

        $this->postJson('/api/v1/admin/login', [
            'email' => $admin->email,
            'password' => 'kata sandi admin aman',
        ])->assertUnauthorized();
        $this->assertGuest();
    }

    public function test_password_admin_dapat_diatur_lewat_prompt_rahasia_artisan(): void
    {
        $admin = User::factory()->admin()->create();

        $this->artisan("contribo:set-admin-password {$admin->github_login}")
            ->expectsQuestion('Password baru (minimal 12 karakter)', 'kata sandi admin aman')
            ->expectsQuestion('Ulangi password', 'kata sandi admin aman')
            ->assertSuccessful();

        $this->assertTrue(Hash::check('kata sandi admin aman', $admin->fresh()->password));
    }

    public function test_perintah_password_admin_menolak_password_kurang_dari_12_karakter(): void
    {
        $admin = User::factory()->admin()->create();

        $this->artisan("contribo:set-admin-password {$admin->github_login}")
            ->expectsQuestion('Password baru (minimal 12 karakter)', 'pendek')
            ->expectsQuestion('Ulangi password', 'pendek')
            ->assertExitCode(1);

        $this->assertNull($admin->fresh()->password);
    }

    public function test_admin_tidak_bisa_masuk_menggunakan_github_oauth(): void
    {
        $admin = User::factory()->admin()->create();
        $github = (new GitHubUser)->map([
            'id' => $admin->github_id,
            'nickname' => $admin->github_login,
            'name' => $admin->name,
            'email' => $admin->email,
            'avatar' => null,
        ]);
        Socialite::shouldReceive('driver->user')->andReturn($github);

        $this->get('/auth/github/callback?code=x')
            ->assertRedirect(config('contribo.frontend_url').'/auth/callback?status=error&reason=admin_password_required');
        $this->assertGuest();
    }

    public function test_onboarding_dan_validasi(): void
    {
        $user = User::factory()->create();

        $this->getJson('/api/v1/me')->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
        $this->actingAs($user)->patchJson('/api/v1/me', ['areas' => ['memasak']])->assertUnprocessable()->assertJsonPath('code', 'validation_failed');
        $this->actingAs($user)->patchJson('/api/v1/me', ['consent' => true, 'areas' => ['web'], 'cv_url' => 'https://example.com/cv', 'role' => 'admin'])
            ->assertOk()->assertJsonPath('data.onboarded', true)->assertJsonPath('data.role', 'user');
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
