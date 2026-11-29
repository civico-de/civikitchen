<?php

declare(strict_types=1);

namespace CiviKitchen\Toolbelt\Cli;

use CiviKitchen\Toolbelt\Process\Runner;
use RuntimeException;

/** A throwaway Standalone stack (app plus MariaDB) described by a generated compose file. */
final class StandaloneStack
{
    private const IMAGE = 'ghcr.io/civico-de/civikitchen:';
    private const WEB_ROOT = '/var/www/html';
    private const SOURCE_LOG = '/usr/local/share/civikitchen/civicrm-source.log';
    // The images' start period plus every retry of their healthcheck.
    private const BOOT_SECONDS = 900;
    // The extension template's sidecars; its browser service is the headless Chrome for Civi\Test\MinkBase.
    private const SIDECARS = '/scaffold/template/extension/.docker/docker-compose.sidecars.yml';

    public function __construct(private readonly Runner $runner)
    {
    }

    /** A bare civikitchen tag such as standalone-6.16 becomes the published image. */
    public static function image(string $argument): string
    {
        return preg_match('#[:/]#', $argument) === 1 ? $argument : self::IMAGE . $argument;
    }

    /** The image's tag as a compose project name part. */
    public static function label(string $image): string
    {
        $tag = substr($image, (int) strrpos($image, ':') + 1);
        return trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($tag)), '-');
    }

    /** A bind mount as compose takes it; :ro keeps the container from writing to the host path. */
    public static function mount(string $value): string
    {
        if (preg_match('#^/[^:]*:/[^:]+(:ro)?$#', $value) !== 1) {
            throw new RuntimeException("--mount takes <absolute host path>:<container path>[:ro], not {$value}");
        }
        return $value;
    }

    /** A comma-separated list of CiviCRM locales, as CIVIKITCHEN_LOCALES takes it. */
    public static function locales(string $value): string
    {
        if (preg_match('/^[a-z]{2,3}_[A-Z]{2}(,[a-z]{2,3}_[A-Z]{2})*$/', $value) !== 1) {
            throw new RuntimeException("--locales takes CiviCRM locales separated by commas, e.g. it_IT,fr_FR, not {$value}");
        }
        return $value;
    }

    /** The localhost URL a published stack listens on. */
    public static function siteUrl(int $port): string
    {
        return "http://localhost:{$port}";
    }

    /**
     * Writes the compose file; a project of that name must not exist yet.
     *
     * With $browser, a headless Chrome shares the app's network, so MinkBase reaches it at localhost:9222.
     *
     * @param list<string> $mounts
     */
    public function prepare(string $project, string $image, array $mounts, ?string $locales, string $file, ?int $httpPort = null, bool $browser = false): string
    {
        $containers = $this->runner->capture(['docker', 'ps', '-a', '-q', '--filter', "label=com.docker.compose.project={$project}"]);
        if ($containers['status'] !== 0) {
            throw new RuntimeException("docker ps failed:\n" . $containers['output']);
        }
        if (trim($containers['output']) !== '') {
            throw new RuntimeException("a stack named {$project} exists; remove it: docker compose -p {$project} down -v");
        }
        $config = [
            'name' => $project,
            'services' => [
                'app' => [
                    'image' => $image,
                    'pull_policy' => 'missing',
                    'depends_on' => ['db' => ['condition' => 'service_healthy']],
                    'environment' => [
                        'CIVICRM_AUTO_INSTALL' => '1',
                        'CIVICRM_DB_HOST' => 'db',
                        'CIVICRM_DB_NAME' => 'civicrm',
                        'CIVICRM_DB_USER' => 'civicrm',
                        'CIVICRM_DB_PASSWORD' => 'civicrm',
                        // The headless test database is created as database root.
                        'CIVICRM_DB_ROOT_PASSWORD' => 'root',
                        // The admin login that `ckcoretest --e2e` signs in as (ADMIN_USER in ~/.cv.json).
                        'CIVIKITCHEN_DEMO_USER' => 'admin',
                    ],
                    'volumes' => $mounts,
                ],
                'db' => [
                    'image' => 'mariadb:11.4',
                    'environment' => [
                        'MARIADB_ROOT_PASSWORD' => 'root',
                        'MARIADB_DATABASE' => 'civicrm',
                        'MARIADB_USER' => 'civicrm',
                        'MARIADB_PASSWORD' => 'civicrm',
                    ],
                    'healthcheck' => [
                        'test' => ['CMD', 'healthcheck.sh', '--connect', '--innodb_initialized'],
                        'interval' => '5s',
                        'timeout' => '5s',
                        'retries' => 30,
                    ],
                ],
            ],
        ];
        if ($httpPort !== null) {
            $config['services']['app']['ports'] = ["127.0.0.1:{$httpPort}:80"];
            $config['services']['app']['environment']['CIVIKITCHEN_SITE_URL'] = self::siteUrl($httpPort);
        }
        if ($locales !== null) {
            $config['services']['app']['environment']['CIVIKITCHEN_LOCALES'] = $locales;
        }
        if ($browser) {
            $config['services']['browser'] = [
                'extends' => ['file' => self::sidecars(), 'service' => 'browser'],
                'pull_policy' => 'missing',
            ];
        }
        file_put_contents($file, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        return $file;
    }

    /** The sidecars file in this checkout, or in the image that mirrors it. */
    public static function sidecars(): string
    {
        return dirname(__DIR__, 5) . self::SIDECARS;
    }

    public function up(string $file, bool $wait): void
    {
        // The browser service keeps the template's opt-in profile; a stack without one ignores it.
        $command = ['docker', 'compose', '-f', $file, '--profile', 'browser', 'up', '-d'];
        if ($wait) {
            array_push($command, '--wait', '--wait-timeout', (string) self::BOOT_SECONDS);
        }
        if ($this->runner->passthrough($command) !== 0) {
            // The caller removes the stack on its way out, so its log goes into the error.
            $log = $this->runner->capture(['docker', 'compose', '-f', $file, 'logs', '--no-color', '--tail', '40', 'app']);
            throw new RuntimeException("the stack of {$file} did not boot. The end of its log:\n" . $log['output']);
        }
        $config = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        $parents = self::mountParents($config['services']['app']['volumes'] ?? []);
        if ($parents !== []) {
            // Docker creates a mount's missing parents as root; www-data writes beside the mount (ckcoretest's tests/).
            $own = $this->runner->capture(['docker', 'compose', '-f', $file, 'exec', '-T', '-u', 'root', 'app',
                'find', ...$parents, '-maxdepth', '0', '-user', 'root', '-exec', 'chown', 'www-data:www-data', '{}', '+']);
            if ($own['status'] !== 0) {
                throw new RuntimeException("could not hand the parents of the mounts in {$file} to www-data:\n" . $own['output']);
            }
        }
    }

    /**
     * The directories below the web root that hold a mount without being part of one.
     *
     * @param list<string> $volumes compose volumes, `<src>:<dst>[:ro]`
     * @return list<string>
     */
    public static function mountParents(array $volumes): array
    {
        $targets = array_map(static fn (string $v): string => rtrim((string) preg_replace('/^.*:(\/[^:]*)(:r[ow])?$/', '$1', $v), '/'), $volumes);
        $parents = [];
        foreach ($targets as $target) {
            for ($dir = dirname($target); str_starts_with($dir, self::WEB_ROOT . '/'); $dir = dirname($dir)) {
                $inMount = array_filter($targets, static fn (string $t): bool => str_starts_with("{$dir}/", "{$t}/"));
                if ($inMount === []) {
                    $parents[$dir] = true;
                }
            }
        }
        $parents = array_keys($parents);
        sort($parents);
        return $parents;
    }

    /** Removes containers and volumes; false when compose could not. */
    public function down(string $file): bool
    {
        return $this->runner->passthrough(['docker', 'compose', '-f', $file, '--profile', 'browser', 'down', '-v', '--remove-orphans']) === 0;
    }

    /** The CiviCRM version, plus the commits a git-built image names. */
    public function core(string $file): string
    {
        $version = $this->runner->captureSeparate([...self::exec($file), 'cv', 'ev', 'echo CRM_Utils_System::version();']);
        if ($version['status'] !== 0) {
            throw new RuntimeException("cv ev failed in the stack of {$file}:\n" . $version['stdout'] . $version['stderr']);
        }
        $core = 'CiviCRM ' . trim($version['stdout']);
        $source = $this->runner->captureSeparate([...self::exec($file), 'cat', self::SOURCE_LOG]);
        if ($source['status'] === 0 && trim($source['stdout']) !== '') {
            $core .= ', ' . implode(', ', array_map('trim', explode("\n", trim($source['stdout']))));
        }
        return $core;
    }

    /**
     * The command prefix that runs in the app container as www-data, from /var/www/html.
     *
     * @return non-empty-list<string>
     */
    public static function exec(string $file): array
    {
        return ['docker', 'compose', '-f', $file, 'exec', '-T', '-u', 'www-data', '-w', '/var/www/html', 'app'];
    }
}
