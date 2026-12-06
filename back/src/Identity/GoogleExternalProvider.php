<?php

declare(strict_types=1);

namespace SymSvel\Module\GoogleLogin\Identity;

use SymSvel\Module\Auth\Identity\ExternalAppGrant;
use SymSvel\Module\Auth\Identity\ExternalAppIdentityProvider;
use SymSvel\Module\Auth\Token\TokenSubject;
use SymSvel\Module\GoogleLogin\Authorization\GoogleAttemptStore;
use SymSvel\Module\GoogleLogin\Oidc\GoogleOidcClient;
use SymSvel\Module\GoogleLogin\Settings\GoogleLoginSettings;

final readonly class GoogleExternalProvider implements ExternalAppIdentityProvider
{
    public function __construct(
        private GoogleLoginSettings $settings,
        private GoogleAttemptStore $attempts,
        private GoogleOidcClient $oidc,
        private GoogleAccountResolver $accounts,
        private GoogleIdentityStore $identities,
    ) {}

    public function providerId(): string { return 'google'; }

    public function redeem(string $code, string $state, string $browserProof, \DateTimeImmutable $now): ?ExternalAppGrant
    {
        if ($code === '' || strlen($code) > 4096) return null;
        $configuration = $this->settings->current();
        if ($configuration === null) return null;
        $fingerprint = $configuration->fingerprint();
        $attempt = $this->attempts->consume($state, $browserProof, $fingerprint, $now);
        if ($attempt === null) return null;
        $identity = $this->oidc->exchange($code, $attempt->authorization, $configuration->clientId,
            $configuration->secret(), $configuration->redirectUri, $now);
        if ($identity === null) return null;
        $reference = null;
        $subject = $this->accounts->resolve($identity, $configuration->registrationEnabled, $now,
            function () use ($fingerprint): bool {
                $current = $this->settings->current(true);
                return $current !== null && hash_equals($fingerprint, $current->fingerprint());
            },
            function (TokenSubject $subject) use ($state, $fingerprint, $identity, $now, &$reference): bool {
                $reference = $this->attempts->bindGrant($state, $fingerprint, $subject->id, GoogleIdentityStore::key($identity), $now);
                return $reference !== null;
            });
        return $subject === null || $reference === null ? null : new ExternalAppGrant('google', $subject, $reference);
    }

    /** Native Auth/TwoFactor already holds the App owner lock. No network here. */
    public function allows(TokenSubject $subject, string $reference, \DateTimeImmutable $now): bool
    {
        if ($subject->context !== 'app') return false;
        try {
            $configuration = $this->settings->current(true);
            if ($configuration === null) return false;
            $hash = $this->attempts->grantIdentity($reference, $subject->id, $configuration->fingerprint(), $now);
            return $hash !== null && $this->identities->ownerByHash($hash, true) === $subject->id;
        } catch (\DomainException) {
            return false;
        }
    }
}
