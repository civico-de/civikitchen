<?php

class Extra extends CRM_Core_DAO implements \Civi\Core\HookInterface
{
    public static function hook_civicrm_cryptoRotateKey($tag, $log): void {}
}
