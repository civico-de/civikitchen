<?php

declare(strict_types=1);

namespace CiviKitchen\PHPStan;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Type\Constant\ConstantStringType;

/**
 * Legacy BAOs come from entity declarations with a table and a DAO class.
 *
 * @implements Collector<Node\Stmt\Return_, string>
 */
final class CredEntityCollector implements Collector
{
    public function getNodeType(): string
    {
        return Node\Stmt\Return_::class;
    }

    public function processNode(Node $node, Scope $scope): ?string
    {
        if (!str_ends_with($scope->getFile(), '.entityType.php') || $node->expr === null
            || $scope->getFunction() !== null || $scope->isInAnonymousFunction()) {
            return null;
        }
        $entity = $scope->getType($node->expr);
        $table = $entity->getOffsetValueType(new ConstantStringType('table'));
        $classes = $entity->getOffsetValueType(new ConstantStringType('class'))->getConstantStrings();
        if (!$table->isNonEmptyString()->yes() || count($classes) !== 1) {
            return null;
        }

        return str_replace('_DAO_', '_BAO_', $classes[0]->getValue());
    }
}
