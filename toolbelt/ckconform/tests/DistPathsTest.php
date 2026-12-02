<?php

declare(strict_types=1);

namespace CiviKitchen\Ckconform\Tests;

use CiviKitchen\Ckconform\DistPaths;
use CiviKitchen\Ckconform\Policy;

final class DistPathsTest extends CheckTestCase
{
    public function testUnifiedConfigNeverShipsByDefault(): void
    {
        $excluded = DistPaths::excluded($this->repo([]));
        self::assertFalse(DistPaths::ships('civikitchen.yaml', $excluded));
    }

    public function testDevelopmentConfigNeverShipsByDefault(): void
    {
        $excluded = DistPaths::excluded($this->repo([]));
        $template = dirname(__DIR__, 3) . '/scaffold/template/extension';
        // composer.json and the changelog are meant for the site that installs the release.
        $scaffolded = array_diff(scandir($template) ?: [], ['.', '..', 'composer.json', 'CHANGELOG.md']);
        // The configs a ck* tool reads from the repo root, beyond what the template scaffolds.
        $read = ['mago.toml', 'phpunit-unit.xml.dist', 'composer-dependency-analyser.php', '.oxlintrc.json', 'vitest.config.ts'];
        foreach ([...$scaffolded, ...$read] as $path) {
            self::assertFalse(DistPaths::ships($path, $excluded), $path);
        }
    }

    public function testSecretConfigurationNeverShipsByDefault(): void
    {
        $excluded = DistPaths::excluded($this->repo([]));
        foreach (['.env', '.env.local', '.netrc', '.npmrc', 'auth.json', 'credentials.json'] as $path) {
            self::assertFalse(DistPaths::ships($path, $excluded), $path);
        }
    }

    public function testNamesNeverShipAtAnyDepth(): void
    {
        $excluded = DistPaths::excluded($this->repo([]));
        foreach (['.gitattributes', 'images/.gitattributes', 'l10n/de/.gitignore', 'frontend/vitest.config.ts', 'frontend/tests/a.test.ts', 'lib/.env.local'] as $path) {
            self::assertFalse(DistPaths::ships($path, $excluded), $path);
        }
        self::assertTrue(DistPaths::ships('images/icon.png', $excluded));
        self::assertTrue(DistPaths::ships('frontend/src/testsuite.ts', $excluded));
    }

    public function testExcludedPathsStayAnchoredAtTheRoot(): void
    {
        $excluded = DistPaths::excluded($this->repo([
            'civikitchen.yaml' => "version: 1\npolicy:\n  dist:\n    exclude:\n      - docs/internal\n      - scripts/\n",
        ]));
        self::assertFalse(DistPaths::ships('docs/internal/plan.md', $excluded));
        self::assertTrue(DistPaths::ships('ang/docs/internal/help.html', $excluded));
        self::assertFalse(DistPaths::ships('scripts/deploy.sh', $excluded));
        self::assertFalse(DistPaths::ships('lib/scripts/run.sh', $excluded));
    }

    public function testUnifiedConfigCannotBeForcedIntoARelease(): void
    {
        $context = $this->repo([
            '__policy_fixture' => "dist_include=civikitchen.yaml -- would disclose development policy\n",
        ]);
        self::assertStringContainsString('protected', implode("\n", DistPaths::problems($context)));
    }

    public function testDistPathsCannotEscapeTheRepository(): void
    {
        $context = $this->repo([
            '__policy_fixture' => "dist_exclude=../outside\n",
        ]);
        self::assertStringContainsString('safe repo-relative path', implode("\n", DistPaths::problems($context)));
    }

    public function testCommaInStructuredPathIsNotAListSeparator(): void
    {
        $context = $this->repo([
            'civikitchen.yaml' => "version: 1\npolicy:\n  dist:\n    exclude:\n      - docs/a,b\n",
        ]);
        $excluded = DistPaths::excluded($context);
        self::assertFalse(DistPaths::ships('docs/a,b', $excluded));
        self::assertTrue(DistPaths::ships('docs/a', $excluded));
        self::assertTrue(DistPaths::ships('b', $excluded));
    }

    public function testReasonDelimiterInExcludePathIsLiteral(): void
    {
        $context = $this->repo([
            'civikitchen.yaml' => "version: 1\npolicy:\n  dist:\n    exclude:\n      - 'docs/foo -- bar'\n",
        ]);
        $excluded = DistPaths::excluded($context);
        self::assertFalse(DistPaths::ships('docs/foo -- bar', $excluded));
        self::assertTrue(DistPaths::ships('docs/foo', $excluded));
    }

    public function testEverySecretPathIsProtectedFromInclude(): void
    {
        foreach (['.netrc', '.npmrc', '.pypirc', 'auth.json', 'credentials.json', '.env.production'] as $path) {
            $context = $this->repo(['__policy_fixture' => "dist_include={$path} -- unsafe fixture\n"]);
            self::assertStringContainsString('protected', implode("\n", DistPaths::problems($context)), $path);
        }
    }

    public function testDeclaredBuildOutputIsStaged(): void
    {
        $context = $this->repo($this->bunBuild(['ang/app.bundle.js', 'dist/lib/']));
        self::assertSame([], DistPaths::problems($context));
        self::assertSame(['ang/app.bundle.js', 'dist/lib'], DistPaths::staged($context));
        self::assertSame(['bun'], Policy::parse($context->read('civikitchen.yaml'))['dist_build_tool']);
    }

    public function testNoBuildDeclaredStagesNothing(): void
    {
        self::assertSame([], DistPaths::staged($this->repo([])));
    }

    public function testBuildOutputTheArchiveLeavesOutIsRefused(): void
    {
        $paths = ['node_modules/lib/dist/lib.min.js', 'tests/fixture.js', '.github/built.js', 'civikitchen.yaml', '.env.production', 'build/app.js'];
        foreach ($paths as $path) {
            $files = $this->bunBuild([$path]);
            $files['civikitchen.yaml'] = str_replace("  dist:\n", "  dist:\n    exclude:\n      - build/\n", $files['civikitchen.yaml']);
            self::assertStringContainsString("leaves out: {$path}", implode("\n", DistPaths::problems($this->repo($files))), $path);
        }
    }

    public function testBuildOutputReincludedByPolicyShips(): void
    {
        $files = $this->bunBuild(['tests/fixture.js']);
        $files['civikitchen.yaml'] = str_replace("  dist:\n", "  dist:\n    include:\n      - path: tests\n        reason: release fixture\n", $files['civikitchen.yaml']);
        self::assertSame([], DistPaths::problems($this->repo($files)));
    }

    public function testBuildOutputMustStayInsideTheRepository(): void
    {
        $problems = DistPaths::problems($this->repo($this->bunBuild(['../outside.js'])));
        self::assertStringContainsString('dist.build.outputs must be a safe repo-relative path: ../outside.js', implode("\n", $problems));
    }

    public function testBunBuildNeedsAnExactPackageManagerPinAndALockfile(): void
    {
        $files = $this->bunBuild(['ang/app.bundle.js']);
        $files['package.json'] = '{"packageManager": "bun@^1.4"}';
        unset($files['bun.lock']);
        $problems = implode("\n", DistPaths::problems($this->repo($files)));
        self::assertStringContainsString('"packageManager": "bun@x.y.z"', $problems);
        self::assertStringContainsString('committed bun.lock', $problems);
    }

    public function testBuildDeclarationNeedsAKnownToolAndDistinctOutputs(): void
    {
        $builds = [
            "tool: npm\n      outputs:\n        - a.js\n",
            "tool: bun\n      outputs:\n        - a.js\n        - a.js\n",
        ];
        foreach ($builds as $build) {
            try {
                Policy::parse("version: 1\npolicy:\n  dist:\n    build:\n      {$build}");
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('dist', $e->getMessage(), $build);
                continue;
            }
            self::fail("the schema accepted: {$build}");
        }
    }

    public function testBuildThatStagesNothingIsRefused(): void
    {
        $files = $this->bunBuild([]);
        $files['civikitchen.yaml'] = "version: 1\npolicy:\n  dist:\n    build:\n      tool: bun\n";
        self::assertStringContainsString('policy.dist.build stages nothing', implode("\n", DistPaths::problems($this->repo($files))));
    }

    public function testDeclaredVendorPackagesAreStagedBesideTheOutputs(): void
    {
        $files = $this->vendorBuild(['mermaid' => ['dist/mermaid.min.js'], '@acme/widget' => ['dist/widget.js', 'LICENSE']]);
        $files['civikitchen.yaml'] = str_replace("      tool: bun\n", "      tool: bun\n      outputs:\n        - ang/app.bundle.js\n", $files['civikitchen.yaml']);
        $context = $this->repo($files);
        self::assertSame([], DistPaths::problems($context));
        self::assertSame([
            'ang/app.bundle.js',
            'dist/vendor/mermaid/dist/mermaid.min.js', 'dist/vendor/mermaid/LICENSE', 'dist/vendor/mermaid/THIRD-PARTY-LICENSES',
            'dist/vendor/@acme/widget/dist/widget.js', 'dist/vendor/@acme/widget/LICENSE', 'dist/vendor/@acme/widget/THIRD-PARTY-LICENSES',
        ], DistPaths::staged($context));
    }

    public function testVendorPackagesAloneAreEnoughToStage(): void
    {
        $context = $this->repo($this->vendorBuild(['mermaid' => ['dist/mermaid.min.js']]));
        self::assertSame([], DistPaths::problems($context));
        self::assertSame(['dist/vendor/mermaid/dist/mermaid.min.js', 'dist/vendor/mermaid/LICENSE', 'dist/vendor/mermaid/THIRD-PARTY-LICENSES'], DistPaths::staged($context));
    }

    public function testVendorPackageNeedsAnExactPinInDependencies(): void
    {
        foreach (['^11.17.2', '~11.17.2', 'latest', '11.x', null] as $pin) {
            $files = $this->vendorBuild(['mermaid' => ['dist/mermaid.min.js']], $pin);
            self::assertStringContainsString(
                'civikitchen.vendor package mermaid needs an exact version in dependencies',
                implode("\n", DistPaths::problems($this->repo($files))),
                var_export($pin, true),
            );
        }
        $files = $this->vendorBuild(['mermaid' => ['dist/mermaid.min.js']]);
        $files['package.json'] = str_replace('"dependencies"', '"devDependencies"', $files['package.json']);
        self::assertStringContainsString('needs an exact version in dependencies', implode("\n", DistPaths::problems($this->repo($files))));
    }

    public function testVendorFilesStayInsideThePackage(): void
    {
        foreach (['../../.env', '/etc/passwd', 'dist/../../x.js', './dist/a.js', 'dist a.js'] as $path) {
            $problems = implode("\n", DistPaths::problems($this->repo($this->vendorBuild(['mermaid' => [$path]]))));
            self::assertStringContainsString('package mermaid lists an unsafe path', $problems, $path);
        }
    }

    public function testVendorDeclarationMustBeAPackageMap(): void
    {
        $shapes = ['[]' => 'must map each npm package', '["mermaid"]' => 'must map each npm package', '{"Not A Package": ["a.js"]}' => 'names no npm package',
            '{"mermaid": []}' => 'package mermaid needs a list of files', '{"mermaid": "dist/a.js"}' => 'package mermaid needs a list of files'];
        foreach ($shapes as $vendor => $expected) {
            $files = $this->vendorBuild([]);
            $files['package.json'] = '{"packageManager": "bun@1.4.0", "dependencies": {"mermaid": "11.17.2"}, "civikitchen": {"vendor": ' . $vendor . '}}';
            self::assertStringContainsString($expected, implode("\n", DistPaths::problems($this->repo($files))), $vendor);
        }
    }

    public function testVendorPackagesNeedTheBunBuild(): void
    {
        $files = $this->vendorBuild(['mermaid' => ['dist/mermaid.min.js']]);
        unset($files['civikitchen.yaml']);
        self::assertStringContainsString('needs policy.dist.build.tool bun', implode("\n", DistPaths::problems($this->repo($files))));
    }

    public function testVendorDirectoryTheArchiveLeavesOutIsRefused(): void
    {
        $files = $this->vendorBuild(['mermaid' => ['dist/mermaid.min.js']]);
        $files['civikitchen.yaml'] = "version: 1\npolicy:\n  dist:\n    exclude:\n      - dist/vendor/\n    build:\n      tool: bun\n";
        self::assertStringContainsString('stages a path the archive leaves out: dist/vendor/mermaid/dist/mermaid.min.js', implode("\n", DistPaths::problems($this->repo($files))));
    }

    public function testEachStagedVendorFileMustShip(): void
    {
        $files = $this->vendorBuild(['mermaid' => ['dist/mermaid.min.js', 'tests/fixture.js', 'dist/extra/a.js']]);
        $files['civikitchen.yaml'] = "version: 1\npolicy:\n  dist:\n    exclude:\n      - dist/vendor/mermaid/dist/extra/\n    build:\n      tool: bun\n";
        $problems = implode("\n", DistPaths::problems($this->repo($files)));
        self::assertStringContainsString('leaves out: dist/vendor/mermaid/tests/fixture.js', $problems);
        self::assertStringContainsString('leaves out: dist/vendor/mermaid/dist/extra/a.js', $problems);
        self::assertStringNotContainsString('dist/mermaid.min.js', $problems);
        self::assertStringNotContainsString('LICENSE', $problems);
    }

    /**
     * @param array<string, list<string>> $vendor
     * @return array<string, string>
     */
    private function vendorBuild(array $vendor, ?string $pin = '11.17.2'): array
    {
        $dependencies = [];
        foreach (array_keys($vendor) as $package) {
            if ($pin !== null) {
                $dependencies[$package] = $package === 'mermaid' ? $pin : '2.1.0';
            }
        }
        $manifest = ['packageManager' => 'bun@1.4.0', 'dependencies' => (object) $dependencies, 'civikitchen' => ['vendor' => (object) $vendor]];

        return [
            'civikitchen.yaml' => "version: 1\npolicy:\n  dist:\n    build:\n      tool: bun\n",
            'package.json' => json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'bun.lock' => '{}',
        ];
    }

    /**
     * @param list<string> $outputs
     * @return array<string, string>
     */
    private function bunBuild(array $outputs): array
    {
        $yaml = "version: 1\npolicy:\n  dist:\n    build:\n      tool: bun\n      outputs:\n";
        foreach ($outputs as $output) {
            $yaml .= "        - '{$output}'\n";
        }

        return ['civikitchen.yaml' => $yaml, 'package.json' => '{"packageManager": "bun@1.4.0"}', 'bun.lock' => '{}'];
    }
}
