<?php

declare(strict_types=1);

namespace SymSvel\Module\GoogleLogin\Oidc;

use Google\Auth\AccessToken;
use Psr\Cache\CacheItemPoolInterface;

/** Use the official Google PHP library, not locally implemented JWT cryptography. */
final readonly class LibraryGoogleSignatureVerifier implements GoogleSignatureVerifier
{
    public function __construct(private CacheItemPoolInterface $cache) {}

    public function verify(string $jwt, string $clientId): ?array
    {
        try {
            $claims = (new AccessToken(null, $this->cache))->verify($jwt, ['audience' => $clientId]);
            return is_array($claims) ? $claims : null;
        } catch (\Exception) {
            // Provider exceptions may contain sensitive data; never propagate them.
            return null;
        }
    }
}
