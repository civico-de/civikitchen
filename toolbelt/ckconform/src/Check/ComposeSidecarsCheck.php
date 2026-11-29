<?php

declare(strict_types=1);

namespace CiviKitchen\Ckconform\Check;

use CiviKitchen\Ckconform\Check;
use CiviKitchen\Ckconform\Context;
use CiviKitchen\Ckconform\Policy;
use CiviKitchen\Ckconform\Reporter;

/**
 * The dev stack takes maildev, phpMyAdmin and the browser from the managed
 * sidecars file. A copy of one in the repo's own compose file keeps its own pin.
 */
final class ComposeSidecarsCheck implements Check
{
    private const DEV = '.docker/docker-compose.yml';
    private const SIDECARS = '.docker/docker-compose.sidecars.yml';

    public function name(): string
    {
        return 'compose-sidecars';
    }

    public function run(Context $context, Reporter $reporter): void
    {
        $dev = $context->read(self::DEV);
        $sidecars = $context->read(self::SIDECARS);
        if ($dev === null || $sidecars === null) {
            return;
        }
        $devConfig = Policy::parseYaml($dev);
        $provided = Policy::parseYaml($sidecars)['services'] ?? null;
        if (!is_array($devConfig) || !is_array($provided)) {
            return;
        }

        $problems = [];
        $include = $devConfig['include'] ?? [];
        if (!in_array(basename(self::SIDECARS), is_array($include) ? $include : [], true)) {
            $problems[] = 'it does not include ' . basename(self::SIDECARS);
        }
        $own = is_array($devConfig['services'] ?? null) ? $devConfig['services'] : [];
        $copies = array_values(array_intersect(array_keys($own), array_keys($provided)));
        if ($copies !== []) {
            $problems[] = 'it defines ' . implode(', ', $copies) . ' itself';
        }

        if ($problems !== []) {
            $reporter->fail(
                self::DEV . ': ' . implode(' and ', $problems) . ' — drop the sidecar services and add'
                . ' `include: [' . basename(self::SIDECARS) . ']`, so the stack runs the versions civikitchen keeps'
            );
        } else {
            $reporter->ok('the dev stack takes its sidecars from ' . self::SIDECARS);
        }
    }
}
