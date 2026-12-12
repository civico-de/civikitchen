<?php

declare(strict_types=1);

namespace CiviKitchen\PHPStan;

use PhpParser\Node\Expr\StaticCall;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\DynamicStaticMethodReturnTypeExtension;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;

/** Let PHPStan follow the crypto service through local variables and branches. */
final class CryptoTokenReturnType implements DynamicStaticMethodReturnTypeExtension
{
    public function getClass(): string
    {
        return 'Civi';
    }

    public function isStaticMethodSupported(MethodReflection $methodReflection): bool
    {
        return strcasecmp($methodReflection->getName(), 'service') === 0;
    }

    public function getTypeFromStaticMethodCall(MethodReflection $methodReflection, StaticCall $methodCall, Scope $scope): ?Type
    {
        $id = CallArgs::value($methodCall, 0, 'id');
        if ($id === null || !(new ConstantStringType('crypto.token'))->isSuperTypeOf($scope->getType($id))->yes()) {
            return null;
        }

        return new ObjectType('Civi\Crypto\CryptoToken');
    }
}
