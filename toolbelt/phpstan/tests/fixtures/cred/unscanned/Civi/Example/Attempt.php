<?php

namespace Civi\Example;

class Attempt
{
    #[\Civi\Core\Attribute\CiviEventListener('hook_civicrm_cryptoRotateKey')]
    public function rotate(): void {}

    public function write(\Civi\Crypto\CryptoToken $token): void
    {
        $token->encrypt('test', 'CRED');
    }
}
