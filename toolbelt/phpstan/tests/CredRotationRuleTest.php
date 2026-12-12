<?php

declare(strict_types=1);

namespace CiviKitchen\PHPStan\Tests;

use CiviKitchen\PHPStan\CredDispatcherCollector;
use CiviKitchen\PHPStan\CredEncryptionCollector;
use CiviKitchen\PHPStan\CredEntityCollector;
use CiviKitchen\PHPStan\CredRotationCollector;
use CiviKitchen\PHPStan\CredRotationRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/** @extends RuleTestCase<CredRotationRule> */
final class CredRotationRuleTest extends RuleTestCase
{
    use ScansFixtures;

    private const ROOT = __DIR__ . '/fixtures/cred';
    private const MESSAGE = 'CRED encryption detected. No hook_civicrm_cryptoRotateKey registration recognised in the analysed extension. '
        . 'If the extension stores this token, rekey it before retiring the old key.';

    private string $root = self::ROOT;

    protected function getCollectors(): array
    {
        return [new CredEncryptionCollector(), new CredRotationCollector(), new CredDispatcherCollector(), new CredEntityCollector()];
    }

    protected function getRule(): Rule
    {
        return new CredRotationRule($this->root);
    }

    public function testReportsEveryWriteWithoutAHandler(): void
    {
        $this->analyse(
            [
                self::ROOT . '/write.php',
                self::ROOT . '/unrelated.php',
                self::ROOT . '/Civi/Example/Unregistered.php',
                self::ROOT . '/unused.php',
            ],
            [[self::MESSAGE, 9], [self::MESSAGE, 10], [self::MESSAGE, 11], [self::MESSAGE, 17], [self::MESSAGE, 22]],
        );
    }

    public function testProceduralHookInAnotherFile(): void
    {
        $this->analyse([self::ROOT . '/write.php', self::ROOT . '/widget.php'], []);
    }

    public function testListenerInAnotherFile(): void
    {
        $this->analyse([self::ROOT . '/write.php', self::ROOT . '/Civi/Example/Listener.php'], []);
    }

    public function testAttributeWithoutTheScanClassesMixinDoesNotRegister(): void
    {
        $this->root = self::ROOT . '/unscanned';
        $this->analyse([$this->root . '/Civi/Example/Attempt.php'], [[self::MESSAGE, 12]]);
    }

    public function testListenerWithAnEventConstant(): void
    {
        $this->analyse([self::ROOT . '/write.php', self::ROOT . '/Civi/Example/ConstantListener.php'], []);
    }

    public function testTaggedServiceWithoutScanning(): void
    {
        $this->root = self::ROOT . '/unscanned';
        $this->analyse([$this->root . '/Civi/Example/Attempt.php', $this->root . '/widget.php'], []);
    }

    public function testUnregisteredDaoOutsideTheScanner(): void
    {
        $this->root = self::ROOT . '/unscanned';
        $this->analyse([$this->root . '/Civi/Example/Attempt.php', $this->root . '/Extra.php'], [[self::MESSAGE, 12]]);
    }

    public function testExplicitRegistration(): void
    {
        $this->analyse([self::ROOT . '/write.php', self::ROOT . '/Dispatcher.php'], []);
    }

    public function testLegacyBaoWithAnEntityDeclaration(): void
    {
        $this->root = self::ROOT . '/unscanned';
        $this->analyse([
            $this->root . '/Civi/Example/Attempt.php',
            $this->root . '/CRM/Widget/BAO/Item.php',
            $this->root . '/schema/Item.entityType.php',
        ], []);
    }

    public function testAnUnregisteredBaoNameIsInsufficient(): void
    {
        $this->root = self::ROOT . '/unscanned';
        $this->analyse([
            $this->root . '/Civi/Example/Attempt.php',
            $this->root . '/CRM/Widget/BAO/Item.php',
        ], [[self::MESSAGE, 12]]);
    }

    public function testIgnoresTestsAndCallsWithoutKnownCredEncryption(): void
    {
        $this->analyse([self::ROOT . '/quiet.php', self::ROOT . '/tests/seed.php'], []);
    }
}
