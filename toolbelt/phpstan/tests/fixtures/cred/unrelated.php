<?php

namespace {
    function other_civicrm_cryptoRotateKey(): void {}
}

namespace Example {
    // function widget_civicrm_cryptoRotateKey() {}
    echo 'hook_civicrm_cryptoRotateKey';

    function widget_civicrm_cryptoRotateKey(): void {}

    class Unscanned
    {
        #[\Civi\Core\Attribute\CiviEventListener('hook_civicrm_cryptoRotateKey')]
        public function rotate(): void {}
    }

    class Unrelated
    {
        #[\Civi\Core\Attribute\CiviEventListener(event: 'hook_civicrm_post')]
        #[CiviEventListener(event: 'hook_civicrm_cryptoRotateKey')]
        public function rotate(): void {}

        public function unrelated(object $other): void
        {
            $other->addListener('hook_civicrm_cryptoRotateKey', static function () {});
        }
    }
}
