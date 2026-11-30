<?php

declare(strict_types=1);

namespace SymSvel\Module\GoogleLogin\Oidc;

final readonly class GoogleAuthorization
{
    public function __construct(
        public string $state,
        public string $nonce,
        public string $pkceVerifier,
    ) {
        foreach ([$state, $nonce, $pkceVerifier] as $secret) {
            if (!preg_match('/^[A-Za-z0-9_-]{43}$/D', $secret)) {
                throw new \InvalidArgumentException('Invalid authorization secret.');
            }
        }
    }

    public static function generate(): self
    {
        return new self(self::random(), self::random(), self::random());
    }

    private static function random(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    public function challenge(): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $this->pkceVerifier, true)), '+/', '-_'), '=');
    }

    /** The redirect URI must already have been derived from the trusted Setup origin. */
    public function url(string $clientId, string $redirectUri): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => 'openid email',
            'state' => $this->state,
            'nonce' => $this->nonce,
            'code_challenge' => $this->challenge(),
            'code_challenge_method' => 'S256',
            'access_type' => 'online',
            'prompt' => 'select_account',
        ], '', '&', PHP_QUERY_RFC3986);
    }
}
