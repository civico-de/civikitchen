<?php

declare(strict_types=1);

namespace CiviKitchen\Ckconform\Tests\Check;

use CiviKitchen\Ckconform\Check\Api4MetaPermissionCheck;
use CiviKitchen\Ckconform\Reporter;
use CiviKitchen\Ckconform\Tests\CheckTestCase;

/**
 * Pins `'meta' => ['administer CiviCRM']`, which on a searchable entity leaves
 * SearchKit's "New Search" blank for every user without that permission.
 */
final class Api4MetaPermissionCheckTest extends CheckTestCase
{
    /** @param array<string, string> $files */
    private function check(string $body, array $files = [], string $namespace = 'Civi\Api4'): Reporter
    {
        $entity = <<<PHP
            <?php

            namespace {$namespace};

            class Widget extends Generic\\DAOEntity {

              const OWN = 'administer Widget';

              public static function permissions(): array {
                {$body}
              }

            }
            PHP;
        $context = $this->repo(['Civi/Api4/Widget.php' => $entity] + $files, git: true);

        return $this->run_(new Api4MetaPermissionCheck(), $context);
    }

    /** @return iterable<string, array{string, string}> */
    public static function closed(): iterable
    {
        yield 'admin only' => ["return ['meta' => ['administer CiviCRM'], 'default' => ['administer CiviCRM']];", "'administer CiviCRM'"];
        yield 'own permission' => ["return ['meta' => ['administer Widget']];", "'administer Widget'"];
        yield 'AND-ed with the open one' => ["return ['meta' => ['access CiviCRM', 'administer Widget']];", "'administer Widget'"];
        yield 'OR without the open one' => ["return ['meta' => [['review Widget', 'administer CiviCRM']]];", "'review Widget' or 'administer CiviCRM'"];
        yield 'assigned' => ["\$p = parent::permissions(); \$p['meta'] = ['administer Widget']; return \$p;", "'administer Widget'"];
        yield 'getFields on its own' => ["return ['getFields' => ['administer Widget']];", "'getFields' needs 'administer Widget'"];
        yield 'core deny constant' => ["return ['meta' => [\\CRM_Core_Permission::ALWAYS_DENY_PERMISSION]];", "'*always deny*'"];
        yield 'overwritten with a stricter one' => ["\$p = ['meta' => ['access CiviCRM']]; \$p['meta'] = ['administer Widget']; return \$p;", "'administer Widget'"];
        yield 'one override left closed' => ["return ['meta' => ['administer Widget'], 'getFields' => ['access CiviCRM']];", "'meta' needs 'administer Widget'"];
        yield 'long array syntax' => ["return array('meta' => array('administer Widget'));", "'administer Widget'"];
        yield 'own class constant' => ["return ['meta' => [self::OWN]];", "'administer Widget'"];
    }

    /** @dataProvider closed */
    public function testFailsWhenDescribingTheEntityNeedsMoreThanAccessCiviCrm(string $body, string $named): void
    {
        $this->assertFails($this->check($body), $named);
    }

    /** @return iterable<string, array{string}> */
    public static function open(): iterable
    {
        yield 'core convention' => ["return ['meta' => ['access CiviCRM'], 'default' => ['administer CiviCRM']];"];
        yield 'no meta key: core supplies it' => ["return ['default' => ['administer CiviCRM']];"];
        yield 'empty list' => ["return ['meta' => [], 'default' => []];"];
        yield 'always allow' => ["return ['meta' => [\\CRM_Core_Permission::ALWAYS_ALLOW_PERMISSION]];"];
        yield 'open alternative' => ["return ['meta' => [['access CiviCRM', 'make online contributions']]];"];
        yield 'restricted data actions' => ["return ['meta' => ['access CiviCRM'], 'get' => ['administer Widget'], 'delete' => [\\CRM_Core_Permission::ALWAYS_DENY_PERMISSION]];"];
        yield 'both actions opened past meta' => ["return ['meta' => ['administer Widget'], 'getFields' => ['access CiviCRM'], 'getActions' => ['access CiviCRM']];"];
        yield 'overwritten with the open one' => ["\$p = ['meta' => ['administer Widget']]; \$p['meta'] = ['access CiviCRM']; return \$p;"];
        yield 'undecidable variable' => ["\$meta = ['administer Widget']; return ['meta' => \$meta];"];
        yield 'undecidable element' => ["return ['meta' => [widget_permission()]];"];
        yield 'constant of an unknown class' => ["return ['meta' => [\\Org\\Other::PERMISSION]];"];
    }

    /** @dataProvider open */
    public function testSilentOnAnOpenOrUndecidableSpec(string $body): void
    {
        $this->assertSilent($this->check($body));
    }

    public function testAConstantFromAnotherClassIsResolved(): void
    {
        $body = "return ['meta' => [\\Civi\\Widget\\Permission::USE]];";
        $class = static fn (string $value): array => [
            'Civi/Widget/Permission.php' => "<?php\nnamespace Civi\\Widget;\nclass Permission {\n  public const USE = '{$value}';\n}\n",
        ];
        $this->assertFails($this->check($body, $class('administer Widget')), "'administer Widget'");
        $this->assertSilent($this->check($body, $class('access CiviCRM')));
    }

    public function testAConstantIsNotGuessedFromACommentOrASecondClassOfThatName(): void
    {
        $body = "return ['meta' => [\\Civi\\Widget\\Permission::USE]];";
        $open = "<?php\nnamespace Civi\\Widget;\nclass Permission {\n  // const USE = 'administer Widget';\n  const USE = 'access CiviCRM';\n}\n";
        $this->assertSilent($this->check($body, ['Civi/Widget/Permission.php' => $open]));
        $this->assertSilent($this->check($body, [
            'Civi/Aside/Permission.php' => "<?php\nnamespace Civi\\Aside;\nclass Permission {\n  const USE = 'administer Widget';\n}\n",
            'Civi/Widget/Permission.php' => $open,
        ]));
    }

    public function testTheNamespaceMayShareTheOpenTagsLine(): void
    {
        $context = $this->repo([
            'Civi/Api4/Widget.php' => "<?php namespace Civi\\Api4;\nclass Widget {\n  public static function permissions() {\n"
                . "    return ['meta' => ['administer Widget']];\n  }\n}\n",
        ], git: true);
        $this->assertFails($this->run_(new Api4MetaPermissionCheck(), $context), "'administer Widget'");
    }

    public function testAReasonedIgnoreIsHonoured(): void
    {
        $this->assertSilent($this->check(
            "// ckconform-ignore api4-meta-permission -- field names are confidential\n"
            . "return ['meta' => ['administer Widget']];",
        ));
    }

    public function testAPermissionsMethodOutsideApi4IsNotJudged(): void
    {
        $body = "return ['meta' => ['administer Widget']];";
        $this->assertSilent($this->check($body, namespace: 'Civi\Widget'));
    }
}
