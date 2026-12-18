<?php

declare(strict_types=1);

namespace CiviKitchen\Toolbelt\Playwright;

use CiviKitchen\Toolbelt\Filesystem\Directory;
use CiviKitchen\Toolbelt\JavaScript\WorkspaceGlobs;
use CiviKitchen\Toolbelt\Process\Runner;
use RuntimeException;

/**
 * A project's image from toolbelt/playwright/Dockerfile: the browsers of the
 * Playwright version its lockfile resolves, its dependency tree, and Bun if it uses Bun.
 */
final class Image
{
    /** Install settings the package managers read next to package.json. */
    private const INSTALL_CONFIG = ['.npmrc', 'bunfig.toml'];

    public function __construct(
        private readonly string $checkoutRoot,
        private readonly Runner $runner,
    ) {
    }

    /** @return list<string> Bun workspace directories relative to the project root */
    public static function workspaceDirectories(string $projectDirectory): array
    {
        if (!is_file("{$projectDirectory}/bun.lock")) {
            return [];
        }
        $workspaces = self::package($projectDirectory)['workspaces'] ?? [];
        $patterns = $workspaces['packages'] ?? $workspaces;
        if ($patterns === []) {
            return [];
        }
        if (!is_array($patterns) || !array_is_list($patterns) || array_filter($patterns, 'is_string') !== $patterns) {
            throw new RuntimeException("{$projectDirectory}/package.json needs a list of workspace globs");
        }
        $directories = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($projectDirectory, \FilesystemIterator::SKIP_DOTS),
            static fn(\SplFileInfo $entry): bool => !$entry->isLink() && ($entry->isDir()
                ? !in_array($entry->getFilename(), ['.git', 'node_modules'], true)
                : $entry->getFilename() === 'package.json' && $entry->isFile()),
        ));
        foreach ($files as $file) {
            $path = substr($file->getPath(), strlen($projectDirectory) + 1);
            if ($path !== '' && WorkspaceGlobs::includes($patterns, $path)) {
                $directories[] = $path;
            }
        }
        sort($directories, SORT_STRING);
        return $directories;
    }

    /**
     * The image tag includes each manifest's path because workspace links depend on it.
     * @param list<string>|null $members Directories returned by workspaceDirectories().
     */
    public function for(string $projectDirectory, ?array $members = null): string
    {
        [$lockFile, $arguments] = $this->packageManager($projectDirectory);
        $paths = ['package.json', $lockFile];
        foreach ($members ?? self::workspaceDirectories($projectDirectory) as $directory) {
            $paths[] = "{$directory}/package.json";
        }
        foreach (self::INSTALL_CONFIG as $config) {
            if (is_file("{$projectDirectory}/{$config}")) {
                $paths[] = $config;
            }
        }
        $files = [];
        foreach (['Dockerfile', 'resolve-core.cjs'] as $input) {
            $files[$input] = file_get_contents("{$this->checkoutRoot}/toolbelt/playwright/{$input}");
        }
        $root = realpath($projectDirectory);
        foreach ($paths as $path) {
            $source = "{$root}/{$path}";
            if (realpath($source) !== $source || !is_file($source) || ($files[$path] = file_get_contents($source)) === false) {
                throw new RuntimeException("expected a readable, regular file at {$source}");
            }
        }
        $tag = 'civikitchen-playwright:' . substr(hash('sha256', serialize([getenv('DOCKER_DEFAULT_PLATFORM'), $files])), 0, 12);
        if ($this->runner->capture(['docker', 'image', 'inspect', $tag])['status'] === 0) {
            return $tag;
        }
        // The legacy builder has neither --output nor stage pruning.
        if ($this->runner->capture(['docker', 'buildx', 'version'])['status'] !== 0) {
            throw new RuntimeException("building {$tag} needs BuildKit: install the docker CLI's buildx plugin");
        }
        $context = Directory::temporary('ck-playwright');
        $export = Directory::temporary('ck-playwright');
        try {
            foreach ($files as $path => $contents) {
                $target = "{$context}/{$path}";
                if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0755, true)) {
                    throw new RuntimeException("could not create the build directory for {$path}");
                }
                if ($contents === false || file_put_contents($target, $contents) === false) {
                    throw new RuntimeException("could not stage {$path} for the Playwright image");
                }
            }
            // The installed tree names the version, so neither lockfile format needs a parser here.
            if ($this->runner->passthrough(['docker', 'build', ...$arguments, '--target', 'playwright-core', '--output', "type=local,dest={$export}", $context]) !== 0) {
                throw new RuntimeException("could not install the dependencies of {$projectDirectory}");
            }
            $core = is_file("{$export}/package.json") ? json_decode((string) file_get_contents("{$export}/package.json"), true) : null;
            $version = is_array($core) ? ($core['version'] ?? null) : null;
            if (!is_string($version) || preg_match('/^\d+\.\d+\.\d+$/', $version) !== 1) {
                throw new RuntimeException("the dependencies of {$projectDirectory} hold no playwright-core release");
            }
            if ($this->runner->passthrough(['docker', 'build', ...$arguments, '--build-arg', "PLAYWRIGHT_VERSION={$version}", '-t', $tag, $context]) !== 0) {
                throw new RuntimeException("could not build the Playwright image {$tag}");
            }
        } finally {
            Directory::remove($context);
            Directory::remove($export);
        }
        return $tag;
    }

    /** @return array<string, mixed> */
    private static function package(string $projectDirectory): array
    {
        $path = "{$projectDirectory}/package.json";
        $package = is_file($path) && !is_link($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (!is_array($package)) {
            throw new RuntimeException("{$path} is missing or not JSON");
        }
        return $package;
    }

    /** @return array{string, list<string>} the lockfile and the build arguments that select its package manager */
    private function packageManager(string $projectDirectory): array
    {
        $package = self::package($projectDirectory);
        $npm = is_file("{$projectDirectory}/package-lock.json");
        if ($npm === is_file("{$projectDirectory}/bun.lock")) {
            throw new RuntimeException("{$projectDirectory} needs exactly one lockfile, package-lock.json or bun.lock");
        }
        if ($npm) {
            return ['package-lock.json', ['--build-arg', 'PACKAGE_MANAGER=npm']];
        }
        $pin = $package['packageManager'] ?? null;
        if (!is_string($pin) || preg_match('/^bun@(\d+\.\d+\.\d+)(?:\+\S+)?$/', $pin, $match) !== 1) {
            throw new RuntimeException("{$projectDirectory}/package.json pins no Bun; bun.lock needs \"packageManager\": \"bun@x.y.z\"");
        }
        return ['bun.lock', ['--build-arg', 'PACKAGE_MANAGER=bun', '--build-arg', "BUN_VERSION={$match[1]}"]];
    }
}
