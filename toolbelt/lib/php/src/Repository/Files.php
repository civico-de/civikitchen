<?php

declare(strict_types=1);

namespace CiviKitchen\Toolbelt\Repository;

use CiviKitchen\Toolbelt\Process\Runner;
use RuntimeException;

final class Files
{
    public function __construct(
        private readonly string $checkoutRoot,
        private readonly Runner $runner = new Runner(),
    ) {
    }

    public function isGitCheckout(): bool
    {
        return $this->git(['rev-parse', '--is-inside-work-tree'])['status'] === 0;
    }

    /**
     * Why git finds no checkout here when the cwd sits in a linked worktree whose
     * git directory is absent, as in a container that mounts only the worktree.
     */
    public static function unmountedWorktreeHint(): ?string
    {
        $gitFile = self::worktreeRoot() . '/.git';
        if (!is_file($gitFile) || preg_match('/^gitdir: (.+)$/m', (string) file_get_contents($gitFile), $match) !== 1) {
            return null;
        }
        $gitDirectory = self::lexicalPath(trim($match[1]), dirname($gitFile));
        if (is_dir($gitDirectory)) {
            return null;
        }
        $commonDirectory = basename(dirname($gitDirectory)) === 'worktrees' ? dirname($gitDirectory, 2) : $gitDirectory;
        return "this linked worktree's git directory {$gitDirectory} is not mounted - start the stack with ckup, "
            . "or mount {$commonDirectory} at that same path.";
    }

    /** An absolute path with `.` and `..` resolved by name, for a path that may not exist. */
    private static function lexicalPath(string $path, string $base): string
    {
        $parts = [];
        foreach (explode('/', str_starts_with($path, '/') ? $path : $base . '/' . $path) as $part) {
            if ($part === '..') {
                array_pop($parts);
            } elseif ($part !== '' && $part !== '.') {
                $parts[] = $part;
            }
        }
        return '/' . implode('/', $parts);
    }

    /** @param list<string> $extensions @param list<string> $scope @return list<string> */
    public function source(array $extensions, array $scope = [], bool $excludeGenerated = true, bool $includeUntracked = false): array
    {
        $patterns = array_map(static fn(string $extension): string => "*.{$extension}", $extensions);
        $flags = $includeUntracked ? ['--cached', '--others', '--exclude-standard'] : [];
        $result = $this->git(['ls-files', ...$flags, '--', ...$patterns]);
        if ($result['status'] !== 0) {
            return [];
        }
        $vendored = $this->vendoredPrefixes();
        $files = array_values(array_filter(preg_split('/\R/', trim($result['output'])) ?: [], function (string $file) use ($vendored, $excludeGenerated): bool {
            if ($file === '' || preg_match('#(^|/)(node_modules|vendor|dist|build|bower_components|packages|\.civikitchen-siblings)/#', $file) === 1
                || preg_match('/\.(min|bundle)\.(js|ts)$/', $file) === 1) {
                return false;
            }
            if ($excludeGenerated && (str_ends_with($file, '.civix.php') || preg_match('#(^|/)DAO/#', $file) === 1)) {
                return false;
            }
            foreach ($vendored as $prefix) {
                if ($file === $prefix || str_starts_with($file, $prefix . '/')) {
                    return false;
                }
            }
            return true;
        }));
        if ($scope !== []) {
            $scoped = $this->git(['ls-files', ...$flags, '--', ...$scope]);
            $allowed = array_flip(preg_split('/\R/', trim($scoped['output'])) ?: []);
            $files = array_values(array_filter($files, static fn(string $file): bool => isset($allowed[$file])));
        }
        sort($files);
        return $files;
    }

    /** @return list<string> */
    public function changedPhp(): array
    {
        // --relative: `git diff` prints paths from the repository root and lists
        // the whole repository, while ls-files below is cwd-relative and scoped.
        $changed = $this->git(['diff', '--name-only', '--relative', '--diff-filter=d', 'HEAD', '--']);
        $new = $this->git(['ls-files', '--others', '--exclude-standard']);
        $files = preg_split('/\R/', trim($changed['output'] . "\n" . $new['output'])) ?: [];
        $files = array_values(array_unique(array_filter($files, static fn(string $file): bool => str_ends_with($file, '.php'))));
        sort($files);
        return $files;
    }

    /** @return list<string> */
    public function vendoredPrefixes(): array
    {
        $prefixes = [];
        foreach ((new Policy($this->checkoutRoot, $this->runner))->values('vendored_paths') as $line) {
            $path = rtrim(explode(' -- ', $line, 2)[0], '/');
            if ($path !== '') {
                $prefixes[] = $path;
            }
        }
        return $prefixes;
    }

    /** @param list<string> $arguments @return array{status:int,output:string} */
    public function git(array $arguments): array
    {
        return $this->runner->capture($this->gitCommand($arguments));
    }

    /**
     * The guarded git command line, for a caller that needs another Runner
     * method than capture(). The guard lives here and nowhere else.
     *
     * @param list<string> $arguments
     * @return non-empty-list<string>
     */
    public function gitCommand(array $arguments): array
    {
        return ['git', '-c', 'safe.directory=' . self::worktreeRoot(), ...$arguments];
    }

    /**
     * The guarded git command line for a work tree the caller names, which is
     * not the one around the cwd.
     *
     * @param list<string> $arguments
     * @return non-empty-list<string>
     */
    public static function gitCommandIn(string $worktree, array $arguments): array
    {
        return ['git', '-C', $worktree, '-c', 'safe.directory=' . $worktree, ...$arguments];
    }

    /**
     * The worktree root around the cwd, for safe.directory; walked, because
     * `rev-parse --show-toplevel` is refused under dubious ownership.
     */
    public static function worktreeRoot(): string
    {
        $directory = (string) getcwd();
        while ($directory !== '' && $directory !== dirname($directory)) {
            if (file_exists($directory . '/.git')) {
                return $directory;
            }
            $directory = dirname($directory);
        }
        return (string) getcwd();
    }
}
