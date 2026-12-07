<?php

namespace App\Services\Portfolio;

/**
 * Penanda kualitas dari daftar file PR (docs/03 §2.2).
 * Hanya peringatan untuk maintainer; tidak pernah memverifikasi atau menolak otomatis.
 */
class QualityAnalyzer
{
    private const GENERATED = '#(^|/)(dist|build|vendor)/|(^|/)(composer\.lock|package-lock\.json|yarn\.lock|pnpm-lock\.yaml|Cargo\.lock|poetry\.lock|Gemfile\.lock)$|\.min\.(js|css)$#i';

    private const BINARY = '#\.(png|jpe?g|gif|webp|ico|pdf|fig|sketch|psd|mp4|webm|woff2?|ttf|zip)$#i';

    /**
     * @param  list<array{filename: string, patch?: string, additions?: int, deletions?: int}>  $files
     * @return list<string>
     */
    public function flags(array $files, bool $hasLinkedIssue = false): array
    {
        $flags = $hasLinkedIssue ? [] : ['no_linked_issue'];
        if ($files === []) {
            return $flags;
        }

        $additions = 0;
        $meaningfulLines = 0;
        $changedWords = 0;
        $whitespaceOnly = true;

        foreach ($files as $file) {
            $additions += $file['additions'] ?? 0;

            if (! isset($file['patch'])) {
                // GitHub tidak mengirim patch untuk berkas biner atau diff yang sangat besar.
                $meaningfulLines += ($file['additions'] ?? 0) + ($file['deletions'] ?? 0);
                $whitespaceOnly = false;

                continue;
            }

            [$added, $removed] = $this->changedLines($file['patch']);
            $meaningfulLines += count(array_filter([...$added, ...$removed], fn (string $line) => trim($line) !== ''));
            $whitespaceOnly = $whitespaceOnly && $this->squash($added) === $this->squash($removed);
            $changedWords += $this->wordDifference($added, $removed);

            if (! isset($file['additions'])) {
                $additions += count($added);
            }
        }

        $binaryOnly = $this->all($files, fn (array $f) => ! isset($f['patch']) && preg_match(self::BINARY, $f['filename']));
        $docsOnly = $this->all($files, fn (array $f) => isset($f['patch']) && str_ends_with(strtolower($f['filename']), '.md'));

        if ($whitespaceOnly) {
            $flags[] = 'whitespace_only';
        }
        if ($docsOnly && $changedWords < 10) {
            $flags[] = 'trivial_docs';
        }
        if ($this->all($files, fn (array $f) => (bool) preg_match(self::GENERATED, $f['filename']))) {
            $flags[] = 'generated_only';
        }
        if ($binaryOnly) {
            $flags[] = 'binary_only';
        } elseif ($meaningfulLines < 5) {
            $flags[] = 'tiny_change';
        }
        if ($additions > 2000) {
            $flags[] = 'bulk_import';
        }

        return $flags;
    }

    /** Sidik jari daftar berkas, untuk mengenali PR berpola sama dari satu penulis. */
    public function signature(array $files): ?string
    {
        $names = array_column($files, 'filename');
        sort($names);

        return $names === [] ? null : sha1(implode("\n", $names));
    }

    private function all(array $files, callable $test): bool
    {
        foreach ($files as $file) {
            if (! $test($file)) {
                return false;
            }
        }

        return true;
    }

    /** @return array{0: list<string>, 1: list<string>} baris ditambah dan baris dihapus */
    private function changedLines(string $patch): array
    {
        $added = $removed = [];
        foreach (explode("\n", $patch) as $line) {
            if (str_starts_with($line, '+')) {
                $added[] = substr($line, 1);
            } elseif (str_starts_with($line, '-')) {
                $removed[] = substr($line, 1);
            }
        }

        return [$added, $removed];
    }

    private function squash(array $lines): string
    {
        return preg_replace('/\s+/', '', implode('', $lines));
    }

    private function wordDifference(array $added, array $removed): int
    {
        $count = fn (array $lines) => array_count_values(preg_split('/\s+/', implode(' ', $lines), -1, PREG_SPLIT_NO_EMPTY));
        $new = $count($added);
        $old = $count($removed);
        $surplus = fn (array $a, array $b) => array_sum(array_map(fn ($word) => max(0, $a[$word] - ($b[$word] ?? 0)), array_keys($a)));

        return max($surplus($new, $old), $surplus($old, $new));
    }
}
