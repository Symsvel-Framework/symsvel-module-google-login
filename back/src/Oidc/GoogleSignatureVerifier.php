<?php

declare(strict_types=1);

namespace SymSvel\Module\GoogleLogin\Oidc;

interface GoogleSignatureVerifier
{
    /** Verify signature using Google certificates; return claims or null. */
    public function verify(string $jwt, string $clientId): ?array;
}
