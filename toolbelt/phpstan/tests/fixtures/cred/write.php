<?php

namespace Example;

use Civi\Crypto\CryptoToken as Token;

function write(Token $token, string $value): void
{
    $token->encrypt($value, 'CRED');
    \Civi::service('crypto.token')->encrypt(keyIdOrTag: 'CRED', plainText: $value);
    Token::encrypt($value, 'CRED');
}

function assigned(string $value): void
{
    $crypto = \Civi::service('crypto.token');
    $crypto->encrypt($value, 'CRED');
}

function singleTag(Token $token): void
{
    $token->encrypt('test', ['CRED']);
}
