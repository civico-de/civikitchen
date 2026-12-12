<?php

declare(strict_types=1);

namespace CiviKitchen\PHPStan;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\ObjectType;

/** @implements Collector<Node\Expr\MethodCall, string> */
final class CredDispatcherCollector implements Collector
{
    public const DIRECT = '@direct';

    public function getNodeType(): string
    {
        return Node\Expr\MethodCall::class;
    }

    public function processNode(Node $node, Scope $scope): ?string
    {
        if (!$node->name instanceof Node\Identifier) {
            return null;
        }
        if ($node->name->toLowerString() === 'addtag') {
            return self::taggedService($node, $scope);
        }
        if ($node->name->toLowerString() !== 'addlistener' || CallArgs::value($node, 1, 'listener') === null) {
            return null;
        }
        $event = CallArgs::value($node, 0, 'eventName');
        if ($event === null || !(new ConstantStringType(CredRotationCollector::EVENT))->isSuperTypeOf($scope->getType($event))->yes()) {
            return null;
        }

        return (new ObjectType('Civi\Core\CiviEventDispatcherInterface'))->isSuperTypeOf($scope->getType($node->var))->yes() ? self::DIRECT : null;
    }

    /** $container->register($id, MyService::class)->addTag('event_subscriber') */
    private static function taggedService(Node\Expr\MethodCall $node, Scope $scope): ?string
    {
        $tag = CallArgs::value($node, 0, 'name');
        $register = $node->var;
        if ($tag === null || !(new ConstantStringType('event_subscriber'))->isSuperTypeOf($scope->getType($tag))->yes()
            || !$register instanceof Node\Expr\MethodCall || !$register->name instanceof Node\Identifier
            || $register->name->toLowerString() !== 'register'
            || !(new ObjectType('Symfony\Component\DependencyInjection\ContainerBuilder'))->isSuperTypeOf($scope->getType($register->var))->yes()) {
            return null;
        }
        $class = CallArgs::value($register, 1, 'class') ?? CallArgs::value($register, 0, 'id');
        $names = $class === null ? [] : $scope->getType($class)->getConstantStrings();

        return count($names) === 1 ? ltrim($names[0]->getValue(), '\\') : null;
    }
}
