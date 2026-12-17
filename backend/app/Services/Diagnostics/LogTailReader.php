<?php

namespace App\Services\Diagnostics;

use App\Support\Diagnostics\SecretMasker;

/**
 * Reads a bounded tail of the application log.
 *
 * Bytes, not lines: a live Laravel log can be gigabytes, and `file()` on one is
 * how a diagnostic page becomes an outage. Seeking to `size - N` costs the same
 * whatever the file size.
 */
final class LogTailReader
{
    public const DEFAULT_BYTES = 524288;

    private const MAX_BYTES = 4194304;

    /**
     * Log files the app owns, newest first.
     *
     * @return list<array{name: string, size: int, modified: int}>
     */
    public function files(): array
    {
        $paths = glob(storage_path('logs/laravel*.log')) ?: [];

        $files = [];
        foreach ($paths as $path) {
            if (! is_file($path) || ! is_readable($path)) {
                continue;
            }

            $files[] = [
                'name' => basename($path),
                'size' => (int) filesize($path),
                'modified' => (int) filemtime($path),
            ];
        }

        usort($files, fn (array $a, array $b): int => $b['modified'] <=> $a['modified']);

        return $files;
    }

    public function defaultFile(): ?string
    {
        $files = $this->files();

        return $files === [] ? null : $files[0]['name'];
    }

    /**
     * Masked lines from the tail of one file, oldest first.
     *
     * @return list<string>
     */
    public function tail(string $name, int $maxBytes = self::DEFAULT_BYTES): array
    {
        $path = $this->resolve($name);

        if ($path === null) {
            return [];
        }

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return [];
        }

        try {
            $size = (int) filesize($path);
            $window = max(1024, min($maxBytes, self::MAX_BYTES));
            $offset = max(0, $size - $window);

            if ($offset > 0) {
                fseek($handle, $offset);
            }

            $chunk = (string) stream_get_contents($handle);
        } finally {
            fclose($handle);
        }

        // Seeking mid-line leaves a fragment at the front; drop it unless we are
        // looking at the whole file.
        if ($size > $window) {
            $firstBreak = strpos($chunk, "\n");
            if ($firstBreak !== false) {
                $chunk = substr($chunk, $firstBreak + 1);
            }
        }

        $chunk = rtrim($chunk);
        if ($chunk === '') {
            return [];
        }

        $lines = preg_split('/\r\n|\n/', $chunk) ?: [];

        return array_map(
            static fn (string $line): string => SecretMasker::mask($line),
            $lines
        );
    }

    /**
     * @param  list<string>  $lines
     * @return list<string>
     */
    public function filter(array $lines, string $level = '', string $keyword = '', int $limit = 300): array
    {
        $level = strtoupper(trim($level));
        $keyword = trim($keyword);

        $matched = [];

        foreach ($lines as $line) {
            if ($level !== '' && ! str_contains(strtoupper($line), '.'.$level.':') && ! str_contains(strtoupper($line), ' '.$level.':')) {
                continue;
            }

            if ($keyword !== '' && stripos($line, $keyword) === false) {
                continue;
            }

            $matched[] = $line;
        }

        return $limit > 0 ? array_slice($matched, -$limit) : $matched;
    }

    /**
     * The exact same masked slice the page shows, never the file itself.
     *
     * @param  list<string>  $lines
     */
    public function download(string $name, array $lines): string
    {
        $header = sprintf(
            "# %s — last %d line(s), tail window, masks applied\n# generated %s\n\n",
            $name,
            count($lines),
            now()->toDateTimeString(),
        );

        return $header.implode("\n", $lines)."\n";
    }

    /**
     * Only files this class enumerated are readable, which stops a crafted name
     * from walking out of storage/logs.
     */
    private function resolve(string $name): ?string
    {
        if ($name === '' || basename($name) !== $name) {
            return null;
        }

        foreach ($this->files() as $file) {
            if ($file['name'] === $name) {
                return storage_path('logs/'.$name);
            }
        }

        return null;
    }
}
