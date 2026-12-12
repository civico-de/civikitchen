<?php

declare(strict_types=1);

namespace CiviKitchen\PHPStan;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Type\Constant\ConstantStringType;

/**
 * @implements Collector<Node\FunctionLike, array{prefix: string}|array{class: string, scan: bool, bao: bool}>
 */
final class CredRotationCollector implements Collector
{
    public const EVENT = 'hook_civicrm_cryptoRotateKey';
    private const SUFFIX = '_civicrm_cryptoRotateKey';

    public function getNodeType(): string
    {
        return Node\FunctionLike::class;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        if ($node instanceof Node\Stmt\Function_ && $scope->getNamespace() === null) {
            $name = $node->name->toString();

            return str_ends_with(strtolower($name), strtolower(self::SUFFIX))
                ? ['prefix' => substr($name, 0, -strlen(self::SUFFIX))] : null;
        }
        if (!$node instanceof Node\Stmt\ClassMethod || !$node->isPublic() || $node->isAbstract()) {
            return null;
        }
        $class = $scope->getClassReflection();
        if ($class === null || $class->isAbstract()) {
            return null;
        }
        $attribute = self::listensForRotation($node, $scope);
        if (!$attribute && !(in_array($node->name->toString(), [self::EVENT, 'on_' . self::EVENT], true)
            && $class->implementsInterface('Civi\Core\HookInterface'))) {
            return null;
        }

        // EventScannerPass also picks up legacy BAOs through AllCoreTables.
        $name = $class->getName();
        $parents = $class->getParentClassesNames();
        $dao = in_array('CRM_Core_DAO', $parents, true);
        $bao = $dao && $node->isStatic() && str_contains($name, '_BAO_')
            && in_array(str_replace('_BAO_', '_DAO_', $name), $parents, true);

        return [
            'class' => $name,
            'scan' => $attribute || ($dao && $node->isStatic()) || $class->implementsInterface('Civi\Core\Service\AutoServiceInterface'),
            'bao' => $bao && $class->implementsInterface('Civi\Core\HookInterface'),
        ];
    }

    private static function listensForRotation(Node\Stmt\ClassMethod $method, Scope $scope): bool
    {
        foreach ($method->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                if ($scope->resolveName($attribute->name) !== 'Civi\Core\Attribute\CiviEventListener') {
                    continue;
                }
                foreach ($attribute->args as $index => $arg) {
                    if (($arg->name === null ? $index === 0 : $arg->name->toString() === 'event')
                        && (new ConstantStringType(self::EVENT))->isSuperTypeOf($scope->getType($arg->value))->yes()) {
                        return true;
                    }
                }
            }
        }

        return false;
    }
}
