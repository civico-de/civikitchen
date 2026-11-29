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
        ], git: true);
        $this->assertOk($this->run_(new ComposeSidecarsCheck(), $context));
    }

    /** A repo from before the sidecars file: its own pins drift from every other repo's. */
    public function testOwnSidecarServicesFail(): void
    {
        $context = $this->repo([
            '.docker/docker-compose.yml' => "name: myext\nservices:\n  app:\n    image: x:1\n"
                . "  maildev:\n    image: maildev/maildev:2.1.0\n  browser:\n    image: chromedp/headless-shell:151.0.7922.109\n",
            '.docker/docker-compose.sidecars.yml' => self::SIDECARS,
        ], git: true);
        $this->assertFails(
            $this->run_(new ComposeSidecarsCheck(), $context),
            '.docker/docker-compose.yml maildev (maildev/maildev:2.1.0), .docker/docker-compose.yml browser',
        );
    }

    /** A second instance under another name, in another compose file, is still a pin of its own. */
    public function testASecondInstanceWithItsOwnTagFails(): void
    {
        $context = $this->repo([
            '.docker/docker-compose.yml' => "name: myext\ninclude: [docker-compose.sidecars.yml]\nservices:\n  app:\n    image: x:1\n",
            '.docker/docker-compose.e2e.yml' => "name: myext-e2e\nservices:\n  maildev2:\n    image: \"maildev/maildev:2.2.1\"\n",
            '.docker/docker-compose.sidecars.yml' => self::SIDECARS,
        ], git: true);
        $this->assertFails($this->run_(new ComposeSidecarsCheck(), $context), '.docker/docker-compose.e2e.yml maildev2');
    }

    /** The documented way to a second instance: extend the managed service, override only what differs. */
    public function testASecondInstanceThatExtendsTheSidecarPasses(): void
    {
        $context = $this->repo([
            '.docker/docker-compose.yml' => "name: myext\ninclude: [docker-compose.sidecars.yml]\nservices:\n  app:\n    image: x:1\n",
            '.docker/docker-compose.e2e.yml' => "name: myext-e2e\nservices:\n  maildev2:\n"
                . "    extends: {file: docker-compose.sidecars.yml, service: maildev}\n    ports: !override [\"127.0.0.1::1080\"]\n",
            '.docker/docker-compose.sidecars.yml' => self::SIDECARS,
        ], git: true);
        $this->assertOk($this->run_(new ComposeSidecarsCheck(), $context));
    }

    /** A deliberately minimal stack (app and db only) has no sidecar pin to drift. */
    public function testAMinimalStackWithoutSidecarsPasses(): void
    {
        $context = $this->repo([
            '.docker/docker-compose.yml' => "name: myext\nservices:\n  app:\n    image: x:1\n  db:\n    image: mariadb:11.4\n",
            '.docker/docker-compose.sidecars.yml' => self::SIDECARS,
        ], git: true);
        $this->assertOk($this->run_(new ComposeSidecarsCheck(), $context));
    }

    /** A repo-only service on another image is the repo's own. */
    public function testAnUnrelatedImagePasses(): void
    {
        $context = $this->repo([
            '.docker/docker-compose.yml' => "name: myext\ninclude: [docker-compose.sidecars.yml]\n"
                . "services:\n  app:\n    image: x:1\n  mail:\n    image: axllent/mailpit:v1.27\n",
            '.docker/docker-compose.sidecars.yml' => self::SIDECARS,
        ], git: true);
        $this->assertOk($this->run_(new ComposeSidecarsCheck(), $context));
    }

    /** Before ckinit --update writes the sidecars file, ckinit --check reports it; this check has nothing to compare. */
    public function testSilentWithoutTheSidecarsFile(): void
    {
        $context = $this->repo([
            '.docker/docker-compose.yml' => "name: myext\nservices:\n  maildev:\n    image: maildev/maildev:2.1.0\n",
        ], git: true);
        $this->assertSilent($this->run_(new ComposeSidecarsCheck(), $context));
    }
}
