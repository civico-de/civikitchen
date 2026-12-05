<?php

declare(strict_types=1);

namespace CiviKitchen\Toolbelt\Cli;

use CiviKitchen\Toolbelt\Process\Runner;
use CiviKitchen\Toolbelt\Runtime\ExtensionInspector;
use RuntimeException;

final class PreviewCommand implements Command
{
    private const USAGE = <<<'TXT'
ck preview [--stop | --remove] [extension-directory]

Start an extension's CiviKitchen dev stack in a separate Compose project and
print its local URLs. The default directory is the current one. An optional
.docker/compose.preview.yml can select a first-boot profile with demo data.
Use --stop to keep the preview data, or --remove to delete its containers and
project volumes. The next start then applies first-boot profiles again.
TXT;

    public function __construct(private readonly string $checkoutRoot, private readonly Runner $runner = new Runner())
    {
    }

    public function run(array $arguments): int
    {
        if ($arguments === ['--help'] || $arguments === ['-h']) {
            echo self::USAGE, "\n";
            return 0;
        }
        $action = in_array($arguments[0] ?? null, ['--stop', '--remove'], true) ? array_shift($arguments) : null;
        if (count($arguments) > 1 || str_starts_with($arguments[0] ?? '', '-')) {
            throw new RuntimeException(self::USAGE);
        }
        $directory = realpath($arguments[0] ?? '.');
        $base = $directory . '/.docker/docker-compose.yml';
        if ($directory === false || !is_file($base)) {
            throw new RuntimeException('preview needs an extension checkout with .docker/docker-compose.yml');
        }
        $key = (new ExtensionInspector(''))->key($directory . '/info.xml');
        if ($key === '') {
            throw new RuntimeException("no extension key in {$directory}/info.xml");
        }
        $label = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($key)), '-');
        $project = 'preview-' . substr($label, 0, 40) . '-' . substr(hash('sha256', $directory), 0, 8);
        $override = $directory . '/.docker/compose.preview.yml';
        $files = [$base, $this->checkoutRoot . '/scaffold/preview/compose.yml'];
        if (is_file($override)) {
            $files[] = $override;
        }
        $env = array_merge(getenv(), [
            'COMPOSE_PROJECT_NAME' => $project,
            'COMPOSE_FILE' => implode(':', $files),
            'COMPOSE_PATH_SEPARATOR' => ':',
            'CK_PROXY' => '1',
        ]);
        if ($action !== null) {
            $command = $action === '--stop' ? ['docker', 'compose', 'stop'] : ['docker', 'compose', 'down', '--volumes'];
            return $this->runner->passthrough($command, $env, $directory);
        }
        $status = $this->runner->passthrough([$this->checkoutRoot . '/scaffold/ckup', '--wait', '--wait-timeout', '900'], $env, $directory);
        if ($status !== 0) {
            return $status;
        }
        $url = $this->runner->capture(['docker', 'compose', 'ps', 'app', '--format', '{{or (.Label "civikitchen.preview") (.Label "civikitchen.url")}}'], $env, $directory);
        if ($url['status'] !== 0 || trim($url['output']) === '') {
            throw new RuntimeException('the preview started but the app has no readable civikitchen.preview or civikitchen.url label: ' . trim($url['output']));
        }
        echo 'Open ', trim($url['output']), "\n";
        return 0;
    }
}
