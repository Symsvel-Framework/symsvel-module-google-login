<?php

declare(strict_types=1);

namespace SymSvel\Module\GoogleLogin\Identity;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use SymSvel\Module\Auth\Identity\AppCredentialConfirmation;
use SymSvel\Module\Auth\Identity\AuthenticatedTokenResolver;
use SymSvel\Module\Auth\Token\DbalTokenStore;
use SymSvel\Module\Auth\Token\TokenSubject;
use SymSvel\Module\GoogleLogin\Authorization\GoogleAttemptStore;
use SymSvel\Module\GoogleLogin\Oidc\GoogleOidcClient;
use SymSvel\Module\GoogleLogin\Settings\GoogleLoginSettings;

/** Profile operations never issue an external or native session. */
final readonly class GoogleProfile
{
    public function __construct(
        private AuthenticatedTokenResolver $sessions,
        private AppCredentialConfirmation $confirmation,
        private DbalTokenStore $tokens,
        private GoogleLoginSettings $settings,
        private GoogleAttemptStore $attempts,
        private GoogleOidcClient $oidc,
        private GoogleAccountResolver $accounts,
        private GoogleIdentityStore $identities,
        private GoogleSecurityContributor $erasure,
    ) {}

    public function status(#[\SensitiveParameter] string $access, \DateTimeImmutable $now): ?array
    {
        $subject = $this->sessions->resolve($access, 'app', $now);
        return $subject === null ? null : [
            'enabled' => $this->settings->current() !== null,
            'linked' => $this->identities->hasIdentity($subject->id),
        ];
    }

    public function start(#[\SensitiveParameter] string $access, #[\SensitiveParameter] string $proof, string $ip, \DateTimeImmutable $now): ?string
    {
        $subject = $this->sessions->resolve($access, 'app', $now);
        $config = $this->settings->current();
        if ($subject === null || $config === null || $this->identities->hasIdentity($subject->id)) return null;
        $attempt = $this->attempts->start($proof, $config->fingerprint(), $ip, $now, 'link', $subject->id);
        return $attempt?->authorization->url($config->clientId, $config->redirectUri);
    }

    public function complete(
        #[\SensitiveParameter] string $access,
        #[\SensitiveParameter] string $code,
        #[\SensitiveParameter] string $state,
        #[\SensitiveParameter] string $proof,
        #[\SensitiveParameter] string $password,
        #[\SensitiveParameter] ?string $factor,
        string $ip,
        \DateTimeImmutable $now,
    ): bool {
        if ($code === '' || strlen($code) > 4096 || $password === '' || strlen($password) > 4096
            || str_contains($password, "\0") || ($factor !== null && strlen($factor) > 32)) return false;
        $subject = $this->sessions->resolve($access, 'app', $now);
        $config = $this->settings->current();
        if ($subject === null || $config === null) return false;
        $fingerprint = $config->fingerprint();
        $attempt = $this->attempts->consume($state, $proof, $fingerprint, $now, 'link', $subject->id);
        if ($attempt === null) return false;
        // The authorization is already spent; never hold a database lock over Google I/O.
        $identity = $this->oidc->exchange($code, $attempt->authorization, $config->clientId, $config->secret(), $config->redirectUri, $now);
        if ($identity === null) return false;
        try {
            return $this->confirmation->execute($access, $password, $factor, $ip, $now,
                function (TokenSubject $confirmed) use ($subject, $fingerprint, $identity, $state, $proof, $now): bool {
                    if ($confirmed != $subject) return false;
                    $current = $this->settings->current(true);
                    if ($current === null || !hash_equals($fingerprint, $current->fingerprint())) return false;
                    if (!$this->attempts->finishLink($state, $proof, $fingerprint, $confirmed->id, GoogleIdentityStore::key($identity), $now)) return false;
                    if (!$this->accounts->associateConfirmed($identity, $confirmed, $now)) {
                        throw new \DomainException('Association unavailable.');
                    }
                    return true;
                });
        } catch (UniqueConstraintViolationException|\DomainException) {
            return false;
        }
    }

    public function unlink(#[\SensitiveParameter] string $access, #[\SensitiveParameter] string $password,
        #[\SensitiveParameter] ?string $factor, string $ip, \DateTimeImmutable $now): bool
    {
        // Intentionally available even when Google Login has been disabled.
        // The local password must work, including for social-only registrations.
        return $this->confirmation->execute($access, $password, $factor, $ip, $now,
            function (TokenSubject $subject) use ($now): bool {
                if (!$this->identities->hasIdentity($subject->id, true)) return false;
                $this->erasure->eraseAppPrincipal($subject->id);
                // Auth already owns the outer transaction. Do not nest revokeWith().
                $this->tokens->revokeSubject($subject, $now);
                return true;
            });
    }
}
