<?php

namespace Tests\Feature;

use App\Models\Issue;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Jumlah query bersifat deterministik, beda dengan latensi (docs/03 §1.3). */
class QueryBudgetTest extends TestCase
{
    use RefreshDatabase;

    private function assertQueriesAtMost(int $max, string $url): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson($url)->assertSuccessful();
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $this->assertLessThanOrEqual($max, count($queries), $url."\n".implode("\n", $queries));
    }

    public function test_anggaran_query_endpoint_utama(): void
    {
        Issue::factory()->count(30)->create();
        // Health melaporkan 503 tanpa detak scheduler.
        Cache::forever('heartbeat:scheduler', now()->timestamp);
        $user = User::factory()->onboarded()->create();

        $this->assertQueriesAtMost(5, '/api/v1/issues');
        $this->assertQueriesAtMost(4, '/api/v1/health');
        $this->assertQueriesAtMost(6, "/api/v1/users/{$user->github_login}/portfolio");

        $this->actingAs($user);
        $this->assertQueriesAtMost(4, '/api/v1/me');
    }
}
