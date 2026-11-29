<?php

declare(strict_types=1);

namespace SymSvel\Module\GoogleLogin\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use SymSvel\Module\GoogleLogin\Oidc\GoogleAuthorization;
use SymSvel\Module\GoogleLogin\Oidc\GoogleIdentity;
use SymSvel\Module\GoogleLogin\Oidc\GoogleOidcClient;
use SymSvel\Module\GoogleLogin\Oidc\GoogleSignatureVerifier;

final class GoogleOidcTest extends TestCase
{
    public function testAuthorizationUsesUniqueSecretsAndS256WithoutExtraScopes(): void
    {
        $auth = GoogleAuthorization::generate();
        self::assertNotSame($auth->state, $auth->nonce);
        self::assertNotSame($auth->state, GoogleAuthorization::generate()->state);
        $url = $auth->url('client', 'https://app.example.test/google-login/callback');
        self::assertSame('accounts.google.com', parse_url($url, PHP_URL_HOST));
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        self::assertSame('openid email', $query['scope']);
        self::assertSame('S256', $query['code_challenge_method']);
        self::assertSame($auth->challenge(), $query['code_challenge']);
        self::assertSame($auth->nonce, $query['nonce']);
        self::assertArrayNotHasKey('client_secret', $query);
        self::assertStringNotContainsString($auth->pkceVerifier, $url);
    }

    public function testVerifiedClaimsRequireAudienceIssuerNonceAndCurrentLifetime(): void
    {
        $now = new \DateTimeImmutable('2026-11-29T09:00:00Z');
        $claims = ['iss' => 'https://accounts.google.com', 'aud' => 'client', 'azp' => 'client',
            'nonce' => 'nonce', 'iat' => $now->getTimestamp(), 'exp' => $now->getTimestamp() + 3600,
            'sub' => 'google-id', 'email' => 'User@gmail.com', 'email_verified' => true];
        $id = GoogleIdentity::fromVerifiedClaims($claims, 'client', 'nonce', $now);
        self::assertSame('google-id', $id?->subject);
        self::assertSame('user@gmail.com', $id?->email);
        self::assertTrue($id?->authoritativeEmail);
        foreach (['iss' => 'evil', 'aud' => 'other', 'azp' => 'other', 'nonce' => 'other', 'sub' => '',
            'exp' => $now->getTimestamp(), 'iat' => $now->getTimestamp() - 601] as $key => $bad) {
            self::assertNull(GoogleIdentity::fromVerifiedClaims(array_replace($claims, [$key => $bad]), 'client', 'nonce', $now), $key);
        }
        $other = GoogleIdentity::fromVerifiedClaims(array_replace($claims, ['email' => 'user@example.test']), 'client', 'nonce', $now);
        self::assertFalse($other?->authoritativeEmail);
        self::assertTrue(GoogleIdentity::fromVerifiedClaims(array_replace($claims, ['email' => 'user@example.test', 'hd' => 'example.test']), 'client', 'nonce', $now)?->authoritativeEmail);
        self::assertNull(GoogleIdentity::fromVerifiedClaims(array_replace($claims, ['email_verified' => false]), 'client', 'nonce', $now)?->email);
    }

    public function testCodeExchangeUsesPinnedServerEndpointAndRejectsUnverifiedToken(): void
    {
        $auth = GoogleAuthorization::generate();
        $now = new \DateTimeImmutable('2026-11-29T09:00:00Z');
        $http = new MockHttpClient(function (string $method, string $url, array $options) use ($auth): MockResponse {
            self::assertSame('POST', $method);
            self::assertSame('https://oauth2.googleapis.com/token', $url);
            self::assertSame(0, $options['max_redirects']);
            parse_str($options['body'], $body);
            self::assertSame($auth->pkceVerifier, $body['code_verifier']);
            self::assertSame('secret', $body['client_secret']);
            return new MockResponse('{"id_token":"unverified","access_token":"ignored"}');
        });
        $verifier = new class implements GoogleSignatureVerifier {
            public function verify(string $jwt, string $clientId): ?array { return null; }
        };
        self::assertNull((new GoogleOidcClient($http, $verifier))->exchange('code', $auth, 'client', 'secret', 'https://app.example.test/google-login/callback', $now));
    }
}
