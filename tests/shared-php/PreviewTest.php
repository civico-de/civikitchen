<?php

declare(strict_types=1);

use CiviKitchen\Toolbelt\Cli\PreviewCommand;
use CiviKitchen\Toolbelt\Process\Runner;
use PHPUnit\Framework\TestCase;

final class PreviewTest extends TestCase
{
    private string $site;

    protected function setUp(): void
    {
        $this->site = sys_get_temp_dir() . '/ck-preview-' . bin2hex(random_bytes(6));
        mkdir($this->site . '/.docker', 0777, true);
        file_put_contents($this->site . '/info.xml', '<extension key="org.example.MyExt"/>');
        touch($this->site . '/.docker/docker-compose.yml');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->site . '/.docker/*') ?: [] as $file) {
            unlink($file);
        }
        unlink($this->site . '/info.xml');
        rmdir($this->site . '/.docker');
        rmdir($this->site);
    }

    public function testStartAndStopAddressTheSamePreviewOnly(): void
    {
        $runner = $this->createMock(Runner::class);
        $project = null;
        $calls = [];
        $runner->method('passthrough')->willReturnCallback(function ($args, $env, $cwd) use (&$project, &$calls) {
            self::assertSame($this->site, $cwd);
            self::assertStringStartsWith('preview-org-example-myext-', $env['COMPOSE_PROJECT_NAME']);
            $project ??= $env['COMPOSE_PROJECT_NAME'];
            self::assertSame($project, $env['COMPOSE_PROJECT_NAME']);
            $calls[] = [$args, $env['COMPOSE_FILE']];
            return 0;
        });
        $runner->expects(self::exactly(2))->method('capture')->willReturn(['status' => 0, 'output' => "http://site.localhost/\n"]);
        $command = new PreviewCommand('/kitchen', $runner);
        $this->expectOutputString("Open http://site.localhost/\nOpen http://site.localhost/\n");
        self::assertSame(0, $command->run([$this->site]));
        touch($this->site . '/.docker/compose.preview.yml');
        self::assertSame(0, $command->run([$this->site]));
        self::assertSame(0, $command->run(['--stop', $this->site]));
        self::assertSame(0, $command->run(['--remove', $this->site]));
        $files = $this->site . '/.docker/docker-compose.yml:/kitchen/scaffold/preview/compose.yml';
        $both = $files . ':' . $this->site . '/.docker/compose.preview.yml';
        $start = ['/kitchen/scaffold/ckup', '--wait', '--wait-timeout', '900'];
        self::assertSame([[$start, $files], [$start, $both], [['docker', 'compose', 'stop'], $both], [['docker', 'compose', 'down', '--volumes'], $both]], $calls);
    }

    public function testStartupFailureIsReturnedWithoutAnnouncingAUrl(): void
    {
        $runner = $this->createMock(Runner::class);
        $runner->method('passthrough')->willReturn(7);
        $runner->expects(self::never())->method('capture');
        self::assertSame(7, (new PreviewCommand('/kitchen', $runner))->run([$this->site]));
    }
}
