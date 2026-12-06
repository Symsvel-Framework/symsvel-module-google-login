<?php

declare(strict_types=1);

namespace SymSvel\Module\GoogleLogin\Tests\Unit;

use Firebase\JWT\JWT;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use SymSvel\Module\GoogleLogin\Oidc\GoogleIdentity;
use SymSvel\Module\GoogleLogin\Oidc\LibraryGoogleSignatureVerifier;

final class LibraryGoogleSignatureVerifierTest extends TestCase
{
    public function testRealRsaVerificationWithCachedJwkRejectsInvalidTokens(): void
    {
        self::assertTrue(class_exists(\phpseclib3\Crypt\RSA::class));
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        self::assertNotFalse($key);
        $private = '';
        self::assertTrue(openssl_pkey_export($key, $private));
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);
        $b64 = static fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
        $cache = new ArrayAdapter();
        $item = $cache->getItem('google_auth_certs_cache|federated_signon_certs_v3');
        $item->set(['keys' => [[
            'kty' => 'RSA', 'alg' => 'RS256', 'kid' => 'fixture-key', 'use' => 'sig',
            'n' => $b64($details['rsa']['n']), 'e' => $b64($details['rsa']['e']),
        ]]]);
        self::assertTrue($cache->save($item));

        $now = new \DateTimeImmutable();
        $clientId = 'synthetic-client.apps.googleusercontent.com';
        $nonce = str_repeat('n', 43);
        $claims = [
            'iss' => 'https://accounts.google.com', 'aud' => $clientId, 'sub' => 'fixture-subject',
            'iat' => $now->getTimestamp(), 'exp' => $now->getTimestamp() + 300,
            'nonce' => $nonce, 'email' => 'fixture@gmail.com', 'email_verified' => true,
        ];
        $verifier = new LibraryGoogleSignatureVerifier($cache);
        $jwt = JWT::encode($claims, $private, 'RS256', 'fixture-key');
        $verified = $verifier->verify($jwt, $clientId);
        self::assertIsArray($verified);
        self::assertTrue(GoogleIdentity::fromVerifiedClaims($verified, $clientId, $nonce, $now)?->authoritativeEmail);
        self::assertNull(GoogleIdentity::fromVerifiedClaims($verified, $clientId, str_repeat('x', 43), $now));

        $parts = explode('.', $jwt);
        $parts[2][0] = $parts[2][0] === 'A' ? 'B' : 'A';
        self::assertNull($verifier->verify(implode('.', $parts), $clientId));
        self::assertNull($verifier->verify($jwt, 'other-client.apps.googleusercontent.com'));
        $expired = array_replace($claims, ['iat' => $now->getTimestamp() - 300, 'exp' => $now->getTimestamp() - 60]);
        self::assertNull($verifier->verify(JWT::encode($expired, $private, 'RS256', 'fixture-key'), $clientId));
    }
}
