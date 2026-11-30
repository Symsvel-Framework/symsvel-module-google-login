<?php

declare(strict_types=1);

namespace SymSvel\Module\GoogleLogin\Oidc;

use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

/** Exchanges a consumed authorization on the backend. No Google token is persisted. */
final readonly class GoogleOidcClient
{
    public function __construct(private HttpClientInterface $http, private GoogleSignatureVerifier $verifier) {}

    public function exchange(string $code, GoogleAuthorization $authorization, string $clientId, #[\SensitiveParameter] string $clientSecret, string $redirectUri, \DateTimeImmutable $now): ?GoogleIdentity
    {
        if ($code === '' || strlen($code) > 4096 || $clientId === '' || $clientSecret === '') {
            return null;
        }
        try {
            $response = $this->http->request('POST', 'https://oauth2.googleapis.com/token', [
                'body' => [
                    'code' => $code,
                    'client_id' => $clientId,
                    'client_secret' => $clientSecret,
                    'redirect_uri' => $redirectUri,
                    'grant_type' => 'authorization_code',
                    'code_verifier' => $authorization->pkceVerifier,
                ],
                'max_redirects' => 0,
                'timeout' => 5,
                'max_duration' => 10,
            ]);
            if ($response->getStatusCode() !== 200) {
                $response->cancel();
                return null;
            }
            $body = $response->toArray(false);
            $jwt = $body['id_token'] ?? null;
            if (!is_string($jwt) || strlen($jwt) > 16384 || $jwt === '') {
                return null;
            }
            $claims = $this->verifier->verify($jwt, $clientId);
            return $claims === null ? null : GoogleIdentity::fromVerifiedClaims($claims, $clientId, $authorization->nonce, $now);
        } catch (ExceptionInterface|\JsonException) {
            return null;
        }
    }
}
