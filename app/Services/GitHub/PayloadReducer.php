<?php

namespace App\Services\GitHub;

/**
 * Menyisakan hanya field yang dipakai dari objek GitHub.
 * Teks body tidak disimpan: hanya mention dan nomor issue yang direferensikan.
 */
class PayloadReducer
{
    public static function reduce(array $payload): array
    {
        $body = $payload['comment']['body'] ?? $payload['pull_request']['body'] ?? $payload['issue']['body'] ?? '';

        return array_filter([
            'action' => $payload['action'] ?? null,
            'repository' => isset($payload['repository']) ? self::pick($payload['repository'], ['id', 'full_name', 'private']) : null,
            'installation' => isset($payload['installation']) ? self::pick($payload['installation'], ['id']) : null,
            'sender' => isset($payload['sender']) ? self::pick($payload['sender'], ['id', 'login']) : null,
            'label' => isset($payload['label']) ? self::pick($payload['label'], ['name']) : null,
            'pull_request' => isset($payload['pull_request']) ? self::pullRequest($payload['pull_request']) : null,
            'issue' => isset($payload['issue']) ? self::issue($payload['issue']) : null,
            'review' => isset($payload['review']) ? [
                ...self::pick($payload['review'], ['id', 'state', 'submitted_at']),
                'user' => self::pick($payload['review']['user'] ?? [], ['id', 'login']),
            ] : null,
            'comment' => isset($payload['comment']) ? self::pick($payload['comment'], ['id']) : null,
            'mentions' => self::mentions((string) $body),
        ], fn ($value) => $value !== null);
    }

    public static function pullRequest(array $pr): array
    {
        preg_match('/\b(?:close[sd]?|fix(?:e[sd])?|resolve[sd]?)\s+#(\d+)/i', (string) ($pr['body'] ?? ''), $linked);

        return [
            ...self::pick($pr, ['id', 'number', 'title', 'state', 'merged', 'merged_at', 'created_at', 'updated_at', 'additions', 'deletions']),
            'head' => self::pick($pr['head'] ?? [], ['sha']),
            'user' => self::pick($pr['user'] ?? [], ['id', 'login']),
            'linked_issue_number' => isset($linked[1]) ? (int) $linked[1] : ($pr['linked_issue_number'] ?? null),
        ];
    }

    public static function issue(array $issue): array
    {
        return [
            ...self::pick($issue, ['id', 'number', 'title', 'state', 'created_at', 'updated_at']),
            'user' => self::pick($issue['user'] ?? [], ['id', 'login']),
            'labels' => array_map(fn ($label) => ['name' => $label['name']], $issue['labels'] ?? []),
        ];
    }

    /** @return list<string> username yang disebut, tanpa menangkap alamat email */
    public static function mentions(string $body): array
    {
        preg_match_all('/(?<![\w`\/])@([A-Za-z0-9](?:[A-Za-z0-9-]{0,38}))/', $body, $matches);

        return array_slice(array_values(array_unique($matches[1])), 0, 20);
    }

    private static function pick(array $source, array $keys): array
    {
        return array_intersect_key($source, array_flip($keys));
    }
}
