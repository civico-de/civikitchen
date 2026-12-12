<?php

namespace Civi\Example;

class ConstantListener
{
    public const ROTATE = 'hook_civicrm_cryptoRotateKey';

    #[\Civi\Core\Attribute\CiviEventListener(self::ROTATE)]
    public function rotate(): void {}
}
