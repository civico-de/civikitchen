<?php

declare(strict_types=1);

namespace CiviKitchen\Ckconform;

/**
 * Docker compose files and what they pull in from other files.
 */
final class Compose
{
    /** Basenames docker compose reads as a stack. */
    public const FILE_PATTERN = '/^(docker-)?compose.*\.ya?ml$/';

    /**
     * Repository-relative paths a compose file in $dir pulls in with `include:` or a
     * service's `extends: {file:}`; a path leaving the repository is dropped.
     *
     * @return list<string>
     */
    public static function pulledIn(string $dir, string $yaml): array
    {
        $resolved = [];
        foreach (self::references($yaml) as $path) {
            $parts = [];
            foreach (explode('/', ($dir === '.' ? '' : $dir . '/') . $path) as $part) {
                if ($part === '..' && $parts === []) {
                    continue 2;
                }
                if ($part === '..') {
                    array_pop($parts);
                } elseif ($part !== '' && $part !== '.') {
                    $parts[] = $part;
                }
            }
            $resolved[] = implode('/', $parts);
        }

        return $resolved;
    }

    /** @return list<string> */
    private static function references(string $yaml): array
    {
        // Compose's own tags (`!reset`, `!override`) would otherwise fail the whole file.
        $compose = Policy::parseYaml($yaml, customTags: true);
        $compose = is_array($compose) ? $compose : [];
        $paths = [];
        foreach (is_array($compose['include'] ?? null) ? $compose['include'] : [] as $entry) {
            array_push($paths, ...(array) (is_array($entry) ? ($entry['path'] ?? []) : $entry));
        }
        foreach (is_array($compose['services'] ?? null) ? $compose['services'] : [] as $service) {
            $paths[] = is_array($service) && is_array($service['extends'] ?? null) ? ($service['extends']['file'] ?? null) : null;
        }

        return array_values(array_filter($paths, static fn (mixed $path): bool => is_string($path) && !str_starts_with($path, '/')));
    }
}
