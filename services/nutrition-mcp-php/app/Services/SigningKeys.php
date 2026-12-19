<?php

namespace App\Services;

use Firebase\JWT\JWT;
use RuntimeException;

class SigningKeys
{
    public static function privateKey(): string
    {
        return self::readKey('private');
    }

    public static function publicKey(): string
    {
        return self::readKey('public');
    }

    public static function kid(?string $pem = null): string
    {
        return substr(hash('sha256', $pem ?? self::publicKey()), 0, 32);
    }

    public static function jwks(): array
    {
        $pem = self::publicKey();
        $key = openssl_pkey_get_public($pem);
        $details = $key === false ? false : openssl_pkey_get_details($key);
        if (($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA) {
            throw new RuntimeException('Passport public signing key is not a valid RSA key.');
        }
        return ['keys' => [['kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => self::kid($pem), 'n' => JWT::urlsafeB64Encode($details['rsa']['n']), 'e' => JWT::urlsafeB64Encode($details['rsa']['e'])]]];
    }

    private static function readKey(string $type): string
    {
        $configured = config("passport.{$type}_key");
        if (is_string($configured) && trim($configured) !== '') {
            return str_replace('\\n', "\n", $configured);
        }
        $path = storage_path("oauth-{$type}.key");
        $pem = is_file($path) && is_readable($path) ? @file_get_contents($path) : false;
        if ($pem === false || trim($pem) === '') {
            throw new RuntimeException("Passport {$type} signing key is unavailable.");
        }
        return $pem;
    }
}
