<?php

namespace Civi\Example;

use Civi\Core\Attribute\CiviEventListener as Listen;

class Listener
{
    #[Listen(priority: 10, event: 'hook_civicrm_cryptoRotateKey')]
    public function rotate(): void {}
}
