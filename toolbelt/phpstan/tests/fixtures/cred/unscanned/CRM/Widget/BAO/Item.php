<?php

class CRM_Widget_BAO_Item extends CRM_Widget_DAO_Item implements \Civi\Core\HookInterface
{
    public static function hook_civicrm_cryptoRotateKey($tag, $log): void {}
}
