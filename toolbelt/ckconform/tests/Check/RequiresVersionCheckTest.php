<?php

declare(strict_types=1);

namespace CiviKitchen\Ckconform\Tests\Check;

use CiviKitchen\Ckconform\Check\RequiresVersionCheck;
use CiviKitchen\Ckconform\Tests\CheckTestCase;

final class RequiresVersionCheckTest extends CheckTestCase
{
    public function testPassesWhenCoreHasNoVersionAndNonCoreHasValidVersions(): void
    {
        $context = $this->withRequires(<<<'XML'
            <ext>org.civicrm.search_kit</ext>
            <ext>org.civicrm.afform</ext>
            <ext version="0.10.0">shuttle</ext>
            <ext version="3.32">org.civicoop.civirules</ext>
            <ext version="0.2.0-alpha.1">civicokit</ext>
        XML);
        $this->assertPasses($this->run_(new RequiresVersionCheck(), $context));
    }

    public function testWarnsWhenNonCoreRequirementHasNoVersion(): void
    {
        $context = $this->withRequires('<ext>shuttle</ext>');
        $this->assertWarns($this->run_(new RequiresVersionCheck(), $context), 'declares no minimum version');
    }

    /** @return iterable<string, array{string}> */
    public static function invalidVersions(): iterable
    {
        yield 'empty' => [''];
        yield 'v prefix' => ['v0.10.0'];
        yield 'gte operator' => ['>=0.10.0'];
        yield 'caret range' => ['^0.10'];
        yield 'leading zero' => ['0.01.0'];
        yield 'single number' => ['1'];
        yield 'build metadata' => ['1.0.0+gff.1'];
    }

    /** @dataProvider invalidVersions */
    public function testFailsOnInvalidVersionAttribute(string $version): void
    {
        $context = $this->withRequires("<ext version=\"{$version}\">shuttle</ext>");
        $this->assertFails($this->run_(new RequiresVersionCheck(), $context), 'shuttle');
    }

    public function testSilentWithoutRequires(): void
    {
        $reporter = $this->run_(new RequiresVersionCheck(), $this->repo([]));
        self::assertSame(0, $reporter->failures());
        self::assertSame(0, $reporter->warnings());
    }

    private function withRequires(string $inner): \CiviKitchen\Ckconform\Context
    {
        return $this->repo([
            'info.xml' => $this->infoXml(extra: "  <requires>\n{$inner}\n  </requires>"),
        ]);
    }
}
