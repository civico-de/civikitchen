<?php

function widget_civicrm_config(&$config): void
{
    \Civi::dispatcher()->addListener('hook_civicrm_cryptoRotateKey', static function ($event) {});
}
