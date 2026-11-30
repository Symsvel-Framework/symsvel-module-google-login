<?php

declare(strict_types=1);

namespace SymSvel\Module\GoogleLogin\Oidc;

/** Only constructed from cryptographically verified claims by GoogleOidcClient. */
final readonly class GoogleIdentity
{
    private function __construct(
        public string $subject,
        public ?string $email,
        public bool $authoritativeEmail,
    ) {}

    /** This method expects claims from the trusted signature verifier, never browser JSON. */
    public static function fromVerifiedClaims(array $claims, string $clientId, string $nonce, \DateTimeImmutable $now): ?self
    {
        $subject = $claims['sub'] ?? null;
        $iat = $claims['iat'] ?? null;
        $exp = $claims['exp'] ?? null;
        $timestamp = $now->getTimestamp();
        if (!in_array($claims['iss'] ?? null, ['https://accounts.google.com', 'accounts.google.com'], true)
            || ($claims['aud'] ?? null) !== $clientId
            || (array_key_exists('azp', $claims) && $claims['azp'] !== $clientId)
            || !is_string($claims['nonce'] ?? null) || !hash_equals($nonce, $claims['nonce'])
            || !is_string($subject) || !preg_match('/^[\x21-\x7e]{1,255}$/D', $subject)
            || !is_int($iat) || !is_int($exp) || $exp <= $timestamp || $iat > $timestamp + 60
            || $iat < $timestamp - 600 || $exp <= $iat) {
            return null;
        }
        $raw = $claims['email'] ?? null;
        $email = is_string($raw) ? strtolower(trim($raw)) : null;
        if ($email === null || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || str_ends_with($email, '@example.invalid') || ($claims['email_verified'] ?? null) !== true) {
            $email = null;
        }
        // Google is authoritative for Gmail and verified Workspace-hosted mailboxes.
        // Other Google-account email claims are not proof of current mailbox ownership.
        $hd = $claims['hd'] ?? null;
        $authoritative = $email !== null && (str_ends_with($email, '@gmail.com')
            || (is_string($hd) && trim($hd) !== ''));
        return new self($subject, $email, $authoritative);
    }
}
