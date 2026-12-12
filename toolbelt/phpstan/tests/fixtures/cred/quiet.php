<?php

namespace Example;

use Civi\Crypto\CryptoToken;

function read(CryptoToken $token, string $value, string $tag, object $other): void
{
    $token->decrypt($value, 'CRED');
    $token->encrypt($value, $tag);
    $token->encrypt($value, 'SIGN');
    $other->encrypt($value, 'CRED');
    \Civi::service('other')->encrypt($value, 'CRED');
    // CryptoToken::encrypt($value, 'CRED');
    echo "CryptoToken::encrypt('value', 'CRED')";
}

function reassigned(string $value): void
{
    $crypto = \Civi::service('crypto.token');
    $crypto = \Civi::service('other');
    $crypto->encrypt($value, 'CRED');
}

function fallbackTags(CryptoToken $token): void
{
    $token->encrypt('test', ['SIGN', 'CRED']);
    $token->encrypt('test', []);
}
