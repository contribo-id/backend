<?php

namespace App\Services\GitHub;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Membuat repo di akun GitHub milik user memakai token OAuth user (scope public_repo),
 * bukan kredensial server. Dipakai saat user mendaftarkan project dari dashboard.
 */
class UserRepositories
{
    /**
     * Buat repo publik kosong. Mengembalikan data repo, atau ['error' => 'exists'|'unauthorized'|'failed'].
     */
    public function create(string $token, string $name, string $description): array
    {
        $response = $this->http($token)->post('/user/repos', [
            'name' => $name,
            'description' => mb_substr($description, 0, 350),
            'private' => false,
            'has_issues' => true,
        ]);

        if ($response->status() === 422) {
            return ['error' => 'exists'];
        }
        if (in_array($response->status(), [401, 403], true)) {
            return ['error' => 'unauthorized'];
        }
        if (! $response->successful()) {
            return ['error' => 'failed'];
        }

        return $response->json();
    }

    /** Tulis README.md awal; isinya judul dan ringkasan project. */
    public function writeReadme(string $token, string $fullName, string $title, string $summary): bool
    {
        return $this->http($token)->put("/repos/{$fullName}/contents/README.md", [
            'message' => 'Tambah README dari Contribo',
            'content' => base64_encode("# {$title}\n\n{$summary}\n"),
        ])->successful();
    }

    /** True bila repo ada dan dapat dibaca publik. */
    public function exists(string $fullName): bool
    {
        return Http::baseUrl('https://api.github.com')->timeout(10)
            ->withHeaders(['Accept' => 'application/vnd.github+json', 'User-Agent' => 'contribo-api'])
            ->get("/repos/{$fullName}")->successful();
    }

    private function http(string $token): PendingRequest
    {
        return Http::baseUrl('https://api.github.com')->timeout(15)->withToken($token)->withHeaders([
            'Accept' => 'application/vnd.github+json',
            'X-GitHub-Api-Version' => config('services.github_app.api_version'),
            'User-Agent' => 'contribo-api',
        ]);
    }
}
