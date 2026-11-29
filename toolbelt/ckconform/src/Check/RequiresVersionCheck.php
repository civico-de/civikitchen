<?php

declare(strict_types=1);

namespace CiviKitchen\Ckconform\Check;

use CiviKitchen\Ckconform\Check;
use CiviKitchen\Ckconform\Context;
use CiviKitchen\Ckconform\Reporter;

/**
 * Validates optional `version="..."` attributes on `info.xml` `<requires><ext>`
 * entries (enforced by `civenv deploy` before mutation; ignored by CiviCRM core),
 * and nudges non-core dependencies to declare a minimum version.
 */
final class RequiresVersionCheck implements Check
{
    private const NUMBER = '(?:0|[1-9][0-9]*)';
    private const IDENTIFIER = '(?:0|[1-9][0-9]*|[0-9]*[A-Za-z-][0-9A-Za-z-]*)';
    private const VERSION_PATTERN = '/^' . self::NUMBER . '\.' . self::NUMBER
        . '(?:\.' . self::NUMBER
        . '(?:-' . self::IDENTIFIER . '(?:\.' . self::IDENTIFIER . ')*)?)?$/';

    public function name(): string
    {
        return 'requires-version';
    }

    public function run(Context $context, Reporter $reporter): void
    {
        $info = $context->infoXml();
        if ($info === null) {
            return;
        }
        $entries = $info->xpath('//requires/ext') ?: [];
        if ($entries === []) {
            return;
        }

        $checked = 0;
        $problems = false;
        foreach ($entries as $ext) {
            $key = trim((string) $ext);
            if ($key === '') {
                continue;
            }
            $checked++;
            $attrs = $ext->attributes();
            $hasVersion = $attrs !== null && isset($attrs['version']);
            if ($hasVersion) {
                $version = trim((string) $attrs['version']);
                if (preg_match(self::VERSION_PATTERN, $version) !== 1) {
                    $shown = $version === '' ? 'is empty' : "'{$version}' is not a plain version";
                    $reporter->fail(
                        "info.xml <requires><ext version=\"…\">{$key}</ext>: {$shown} — "
                        . 'use a plain minimum version like 0.10.0 or 3.32 (no v prefix, >=, or ^)'
                    );
                    $problems = true;
                }
                continue;
            }
            if (!str_starts_with($key, 'org.civicrm.')) {
                $reporter->warn(
                    "info.xml <requires><ext>{$key}</ext> declares no minimum version — "
                    . 'add version="X.Y.Z" so civenv deploy refuses an outdated target before mutation'
                );
                $problems = true;
            }
        }

        if ($checked > 0 && !$problems) {
            $reporter->ok("info.xml <requires> versions are valid ({$checked} checked)");
        }
    }
}
