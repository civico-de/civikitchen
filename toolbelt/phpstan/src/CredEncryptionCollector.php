<?php

declare(strict_types=1);

namespace CiviKitchen\PHPStan;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\ObjectType;

/** @implements Collector<Node\Expr\CallLike, int> */
final class CredEncryptionCollector implements Collector
{
    private const TOKEN = 'Civi\Crypto\CryptoToken';

    public function getNodeType(): string
    {
        return Node\Expr\CallLike::class;
    }

    public function processNode(Node $node, Scope $scope): ?int
    {
        if (!($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall || $node instanceof Node\Expr\StaticCall)
            || !$node->name instanceof Node\Identifier || $node->name->toLowerString() !== 'encrypt') {
            return null;
        }
        $tag = CallArgs::value($node, 1, 'keyIdOrTag');
        if ($tag === null) {
            return null;
        }
        $type = $scope->getType($tag);
        if ($type->isArray()->yes() && $type->isIterableAtLeastOnce()->yes()) {
            $type = $type->getIterableValueType();
        }
        if (!(new ConstantStringType('CRED'))->isSuperTypeOf($type)->yes()) {
            return null;
        }
        if ($node instanceof Node\Expr\StaticCall) {
            $matches = $node->class instanceof Node\Name && strcasecmp($scope->resolveName($node->class), self::TOKEN) === 0;
        } else {
            $matches = (new ObjectType(self::TOKEN))->isSuperTypeOf($scope->getType($node->var))->yes();
        }

        return $matches ? $node->getStartLine() : null;
    }
}
