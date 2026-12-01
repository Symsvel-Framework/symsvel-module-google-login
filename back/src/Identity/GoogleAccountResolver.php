<?php

declare(strict_types=1);

namespace SymSvel\Module\GoogleLogin\Identity;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use SymSvel\Module\Auth\Identity\TransactionalPrincipalStatus;
use SymSvel\Module\Auth\Token\TokenSubject;
use SymSvel\Module\GoogleLogin\Oidc\GoogleIdentity;
use SymSvel\Module\Users\Auth\UserPasswordResetIdentity;
use SymSvel\Module\Users\Service\UserAdministration;

/**
 * Internal post-OIDC account operation. Never accept GoogleIdentity from HTTP JSON.
 * Users owns creation, mailbox confirmation and the account row lock.
 */
final readonly class GoogleAccountResolver
{
    public function __construct(
        private Connection $db,
        private GoogleIdentityStore $identities,
        private UserAdministration $users,
        private UserPasswordResetIdentity $mailboxes,
        private TransactionalPrincipalStatus $status,
    ) {}

    /**
     * The future provider must check current Settings under the same transaction
     * via the supplied authorization guard. No external HTTP inside the transaction.
     *
     * @param callable(): bool $configurationStillValid
     */
    public function resolve(GoogleIdentity $identity, bool $allowRegistration, \DateTimeImmutable $now, callable $configurationStillValid, ?callable $onResolved = null): ?TokenSubject
    {
        if ($this->db->isTransactionActive()) throw new \LogicException('Account resolver owns its transaction.');
        try {
            return $this->db->transactional(function () use ($identity, $allowRegistration, $now, $configurationStillValid, $onResolved): ?TokenSubject {
                $owner = $this->identities->owner($identity);
                if ($owner !== null) {
                    $subject = new TokenSubject('app', $owner);
                    // Re-read association after locking the owner: purge/unlink may
                    // have removed it between the initial read and row lock.
                    if (!$this->status->lockActive($subject) || $configurationStillValid() !== true
                        || $this->identities->owner($identity, true) !== $owner) return null;
                    if ($onResolved !== null && $onResolved($subject) !== true) throw new \DomainException('External grant unavailable.');
                    return $subject;
                }
                if (!$allowRegistration || !$identity->authoritativeEmail || $identity->email === null) return null;
                // Users owns the distinct external-registration credential state.
                // A duplicate email throws; never reuse or confirm that account.
                $id = $this->users->createExternal($identity->email, $now);
                $subject = new TokenSubject('app', $id);
                if (!$this->mailboxes->confirmEmail($subject, hash('sha256', $identity->email), $now)
                    || !$this->status->lockActive($subject) || $configurationStillValid() !== true) {
                    throw new \DomainException('Unable to confirm new account.');
                }
                $this->identities->attach($identity, $id, $now);
                if ($onResolved !== null && $onResolved($subject) !== true) throw new \DomainException('External grant unavailable.');
                return $subject;
            });
        } catch (UniqueConstraintViolationException|\DomainException) {
            // All writes, including creation of the Users account, are rolled back.
            return null;
        }
    }

    /**
     * Internal profile operation; caller must supply a freshly reauthenticated
     * App subject (password AND native 2FA where applicable), and verified
     * browser-bound OIDC link attempt. Not an HTTP endpoint.
     *
     * @param callable(): bool $authorizationStillValid
     */
    public function associate(GoogleIdentity $identity, TokenSubject $subject, \DateTimeImmutable $now, callable $authorizationStillValid): bool
    {
        if ($subject->context !== 'app') return false;
        if ($this->db->isTransactionActive()) throw new \LogicException('Account resolver owns its transaction.');
        try {
            return $this->db->transactional(function () use ($identity, $subject, $now, $authorizationStillValid): bool {
                if (!$this->status->lockActive($subject) || $authorizationStillValid() !== true) return false;
                return $this->associateConfirmed($identity, $subject, $now);
            });
        } catch (UniqueConstraintViolationException|\DomainException) {
            return false;
        }
    }

    /** Only called within a locally confirmed App mutation transaction. */
    public function associateConfirmed(GoogleIdentity $identity, TokenSubject $subject, \DateTimeImmutable $now): bool
    {
        if (!$this->db->isTransactionActive() || $subject->context !== 'app') return false;
        if ($this->identities->owner($identity, true) !== null || $this->identities->hasIdentity($subject->id, true)) return false;
        $this->identities->attach($identity, $subject->id, $now);
        return true;
    }
}
