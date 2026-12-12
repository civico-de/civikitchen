<?php

namespace Civi\Example;

class Unregistered implements \Civi\Core\HookInterface
{
    public function hook_civicrm_cryptoRotateKey($tag, $log): void {}
}
