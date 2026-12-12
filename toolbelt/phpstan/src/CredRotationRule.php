<?php

declare(strict_types=1);

namespace CiviKitchen\PHPStan;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\CollectedDataNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/** @implements Rule<CollectedDataNode> */
final class CredRotationRule implements Rule
{
    private string $root;

    public function __construct(string $extensionDir)
    {
        $this->root = rtrim($extensionDir, '/') . '/';
    }

    public function getNodeType(): string
    {
        return CollectedDataNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $writes = $node->get(CredEncryptionCollector::class);
        if ($writes === [] || $node->isOnlyFilesAnalysis()) {
            return [];
        }
        $registration = ExtensionBoundary::hookRegistration($this->root);
        if ($registration === null) {
            return [];
        }
        $services = [];
        foreach ($node->get(CredDispatcherCollector::class) as $file => $registrations) {
            if (!$this->belongsToExtension($file)) {
                continue;
            }
            foreach ($registrations as $service) {
                if ($service === CredDispatcherCollector::DIRECT) {
                    return [];
                }
                $services[$service] = true;
            }
        }
        $baos = [];
        if ($registration['entities']) {
            foreach ($node->get(CredEntityCollector::class) as $file => $classes) {
                if (str_starts_with($file, $this->root . 'schema/')) {
                    $baos += array_fill_keys($classes, true);
                }
            }
        }
        foreach ($node->get(CredRotationCollector::class) as $file => $handlers) {
            if (!$this->belongsToExtension($file)) {
                continue;
            }
            foreach ($handlers as $handler) {
                if (isset($handler['prefix'])) {
                    if (strcasecmp($handler['prefix'], $registration['prefix']) === 0
                        && $file === $this->root . $registration['prefix'] . '.php') {
                        return [];
                    }
                    continue;
                }
                $class = $handler['class'];
                if (isset($services[$class]) || ($handler['bao'] && isset($baos[$class]))
                    || ($registration['scanClasses'] && $handler['scan'] && $this->scannerFinds($file, $class))) {
                    return [];
                }
            }
        }

        $errors = [];
        foreach ($writes as $file => $lines) {
            if (!$this->belongsToExtension($file)) {
                continue;
            }
            foreach ($lines as $line) {
                $errors[] = RuleErrorBuilder::message('CRED encryption detected. No hook_civicrm_cryptoRotateKey registration recognised in the analysed extension. '
                    . 'If the extension stores this token, rekey it before retiring the old key.')
                    ->identifier('ck.crypto.missingRotation')->file($file)->line($line)->build();
            }
        }

        return $errors;
    }

    private function scannerFinds(string $file, string $class): bool
    {
        $path = substr($file, strlen($this->root));
        if (!preg_match('~^(Civi|CRM)/(.*/)?[A-Z][a-zA-Z0-9]*\.php$~', $path)) {
            return false;
        }
        $separator = str_starts_with($path, 'CRM/') ? '_' : '\\';

        return str_replace('/', $separator, substr($path, 0, -4)) === $class;
    }

    private function belongsToExtension(string $file): bool
    {
        return str_starts_with($file, $this->root) && !str_starts_with($file, $this->root . 'tests/');
    }
}
