<?php

declare(strict_types=1);

namespace CiviKitchen\Ckconform\Tests\Check;

use CiviKitchen\Ckconform\Check\ComposeSidecarsCheck;
use CiviKitchen\Ckconform\Tests\CheckTestCase;

final class ComposeSidecarsCheckTest extends CheckTestCase
{
    private const SIDECARS = "services:\n  maildev:\n    image: maildev/maildev:2.2.1\n"
        . "  browser:\n    profiles: [browser]\n    image: chromedp/headless-shell:158.0.8127.18\n";

    /** The template's dev stack as ckinit seeds it. */
    public function testTheTemplateLayoutPasses(): void
    {
        $context = $this->repo([
            '.docker/docker-compose.yml' => "name: myext\n\ninclude:\n  - docker-compose.sidecars.yml\n\n"
                . "services:\n  app:\n    image: x:1\n  db:\n    image: mariadb:11.4\n",
            '.docker/docker-compose.sidecars.yml' => self::SIDECARS,
        ]);
        $this->assertOk($this->run_(new ComposeSidecarsCheck(), $context));
    }

    /** A repo from before the sidecars file: its own pins drift from every other repo's. */
    public function testOwnSidecarServicesFail(): void
    {
        $context = $this->repo([
            '.docker/docker-compose.yml' => "name: myext\nservices:\n  app:\n    image: x:1\n"
                . "  maildev:\n    image: maildev/maildev:2.1.0\n  browser:\n    image: chromedp/headless-shell:151.0.7922.109\n",
            '.docker/docker-compose.sidecars.yml' => self::SIDECARS,
        ]);
        $this->assertFails(
            $this->run_(new ComposeSidecarsCheck(), $context),
            'does not include docker-compose.sidecars.yml and it defines maildev, browser itself',
        );
    }

    /** A repo-only service named like no sidecar is the repo's own. */
    public function testAnIncludedStackWithItsOwnExtraServicePasses(): void
    {
        $context = $this->repo([
            '.docker/docker-compose.yml' => "name: myext\ninclude: [docker-compose.sidecars.yml]\n"
                . "services:\n  app:\n    image: x:1\n  redis:\n    image: redis:7.4\n",
            '.docker/docker-compose.sidecars.yml' => self::SIDECARS,
        ]);
        $this->assertOk($this->run_(new ComposeSidecarsCheck(), $context));
    }

    /** Before ckinit --update writes the sidecars file, ckinit --check reports it; this check has nothing to compare. */
    public function testSilentWithoutTheSidecarsFile(): void
    {
        $context = $this->repo([
            '.docker/docker-compose.yml' => "name: myext\nservices:\n  maildev:\n    image: maildev/maildev:2.1.0\n",
        ]);
        $this->assertSilent($this->run_(new ComposeSidecarsCheck(), $context));
    }
}
