<?php

declare(strict_types=1);

namespace CiviKitchen\Ckconform\Check;

use CiviKitchen\Ckconform\Check;
use CiviKitchen\Ckconform\Context;
use CiviKitchen\Ckconform\Policy;
use CiviKitchen\Ckconform\Reporter;

/**
 * The images of the managed sidecars file (maildev, phpMyAdmin, the browser)
 * are pinned there only. A service elsewhere that names one keeps its own pin;
 * it includes the file or extends the service instead. A stack without them passes.
 */
final class ComposeSidecarsCheck implements Check
{
    private const SIDECARS = '.docker/docker-compose.sidecars.yml';

    public function name(): string
    {
        return 'compose-sidecars';
    }

    public function run(Context $context, Reporter $reporter): void
    {
        $provided = Policy::parseYaml($context->read(self::SIDECARS) ?? '')['services'] ?? null;
        if (!is_array($provided)) {
            return;
        }
        $images = [];
        foreach ($provided as $service) {
            if (is_array($service) && is_string($service['image'] ?? null)) {
                $images[] = ImageReference::repository($service['image']);
            }
        }

        $pinned = [];
        foreach ($context->composeFiles() as $file) {
            if ($file === self::SIDECARS) {
                continue;
            }
            // Custom tags: compose's `!override` and `!reset` are ordinary in an override file.
            $config = Policy::parseYaml($context->read($file) ?? '', $error, true);
            if ($error !== null) {
                $reporter->warn("{$file} {$error}; its images were not compared with the sidecars");
                continue;
            }
            $services = is_array($config) ? ($config['services'] ?? null) : null;
            foreach (is_array($services) ? $services : [] as $name => $service) {
                $image = is_array($service) ? ($service['image'] ?? null) : null;
                if (is_string($image) && in_array(ImageReference::repository($image), $images, true)) {
                    $pinned[] = "{$file} {$name} ({$image})";
                }
            }
        }

        if ($pinned !== []) {
            $reporter->fail(
                'a sidecar image pinned outside ' . self::SIDECARS . ': ' . implode(', ', $pinned)
                . ' — include that file, or for a second instance `extends: {file: docker-compose.sidecars.yml,'
                . ' service: <name>}`, so the stack runs the versions civikitchen keeps'
            );
        } else {
            $reporter->ok('every sidecar image is pinned in ' . self::SIDECARS);
        }
    }
}
