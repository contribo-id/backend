<?php

namespace App\Services\GitHub;

use App\Exceptions\RateBudgetExceeded;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Pembaca GitHub REST API milik server.
 * Urutan kredensial: GitHub App, lalu GITHUB_API_TOKEN, lalu anonim (60 request/jam).
 */
class GitHubClient
{
    /**
     * @param  bool  $critical  false untuk backfill dan data pelengkap; ditahan lebih dulu saat kuota menipis
     * @param  bool  $cache  false agar isi respons (misalnya patch kode) tidak ikut disimpan
     */
    public function get(string $path, array $query = [], bool $critical = true, bool $cache = true): array
    {
        $this->guardBudget($critical);

        $key = 'github:etag:'.sha1($path.'?'.http_build_query($query));
        $cached = $cache ? Cache::get($key) : null;
        $token = $this->token();

        $request = Http::baseUrl('https://api.github.com')->timeout(10)->withHeaders(array_filter([
            'Accept' => 'application/vnd.github+json',
            'X-GitHub-Api-Version' => config('services.github_app.api_version'),
            'User-Agent' => 'contribo-api',
            'If-None-Match' => $cached['etag'] ?? null,
        ]));

        $response = ($token ? $request->withToken($token) : $request)->get($path, $query);
        $this->trackBudget($response);

        // 304 tidak mengurangi kuota; pakai salinan sebelumnya.
        if ($response->status() === 304) {
            return $cached['body'];
        }

        $body = $response->throw()->json();

        if ($cache && $response->header('ETag') !== '') {
            Cache::put($key, ['etag' => $response->header('ETag'), 'body' => $body], now()->addDay());
        }

        return $body;
    }

    /** Request yang diautentikasi sebagai GitHub App, dipakai untuk delivery webhook. */
    public function asApp(): PendingRequest
    {
        return Http::baseUrl('https://api.github.com')->timeout(10)->withToken($this->appJwt())->withHeaders([
            'Accept' => 'application/vnd.github+json',
            'X-GitHub-Api-Version' => config('services.github_app.api_version'),
            'User-Agent' => 'contribo-api',
        ]);
    }

    /**
     * Ambang docs/02 §5.1 dinyatakan sebagai porsi limit: pada 5.000/jam berarti
     * non-kritis berhenti di sisa 1.000 dan semuanya di sisa 200.
     */
    private function guardBudget(bool $critical): void
    {
        // Limit berbeda per kredensial (anonim 60/jam), jadi tidak ditebak sebelum GitHub menyebutnya.
        $limit = Cache::get('github:limit');
        $exhausted = $limit !== null && Cache::get('github:remaining', $limit) <= (int) ceil($limit * ($critical ? 0.04 : 0.2));

        if (Cache::has('github:blocked') || $exhausted) {
            throw new RateBudgetExceeded('Kuota GitHub API dihemat, coba lagi setelah reset.');
        }
    }

    private function trackBudget(Response $response): void
    {
        if ($response->header('x-ratelimit-remaining') !== '') {
            $reset = max(60, (int) $response->header('x-ratelimit-reset') - time());
            Cache::put('github:remaining', (int) $response->header('x-ratelimit-remaining'), $reset);

            if ($response->header('x-ratelimit-limit') !== '') {
                Cache::put('github:limit', (int) $response->header('x-ratelimit-limit'), $reset);
            }
        }

        $limited = $response->status() === 429
            || ($response->status() === 403 && ($response->header('retry-after') !== '' || str_contains(strtolower($response->body()), 'rate limit')));

        if (! $limited) {
            if ($response->successful()) {
                Cache::forget('github:strikes');
            }

            return;
        }

        // Tanpa retry-after: mulai 60 detik lalu berlipat, paling lama satu jam.
        $strikes = (int) Cache::get('github:strikes', 0);
        $wait = (int) $response->header('retry-after') ?: min(3600, 60 * 2 ** $strikes);
        Cache::put('github:strikes', $strikes + 1, 7200);
        Cache::put('github:blocked', true, max(60, $wait));
    }

    private function token(): ?string
    {
        $config = config('services.github_app');

        if (! $config['app_id'] || ! $config['installation_id'] || ! $config['private_key_path']) {
            return $config['token'] ?: null;
        }

        // Token instalasi berlaku 60 menit.
        return Cache::remember('github:installation-token', 3000, fn () => Http::withToken($this->appJwt())
            ->withHeaders(['Accept' => 'application/vnd.github+json', 'User-Agent' => 'contribo-api'])
            ->post("https://api.github.com/app/installations/{$config['installation_id']}/access_tokens")
            ->throw()
            ->json('token'));
    }

    private function appJwt(): string
    {
        $encode = fn (string $value) => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        $payload = $encode(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])).'.'.$encode(json_encode([
            'iat' => time() - 60,
            'exp' => time() + 540,
            'iss' => (string) config('services.github_app.app_id'),
        ]));

        $key = file_get_contents(config('services.github_app.private_key_path'));
        if (! openssl_sign($payload, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Private key GitHub App tidak bisa dipakai.');
        }

        return $payload.'.'.$encode($signature);
    }
}
