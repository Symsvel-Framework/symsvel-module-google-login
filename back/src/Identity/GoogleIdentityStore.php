<?php

declare(strict_types=1);

namespace SymSvel\Module\GoogleLogin\Identity;

use Doctrine\DBAL\Connection;
use SymSvel\Module\GoogleLogin\Oidc\GoogleIdentity;

/** The module stores only a deterministic digest of the verified Google sub, never email or tokens. */
final readonly class GoogleIdentityStore
{
    private const TABLE = 'symsvel_google_login_identities';

    public function __construct(private Connection $db) {}

    private static function key(GoogleIdentity $identity): string
    {
        // Google sub is case-sensitive, independent of database collation.
        return hash('sha256', "google\0".$identity->subject);
    }

    public function owner(GoogleIdentity $identity): ?int
    {
        $id = $this->db->fetchOne('SELECT user_id FROM '.self::TABLE.' WHERE subject_hash = ?', [self::key($identity)]);
        return $id === false ? null : (int) $id;
    }

    public function hasIdentity(int $userId): bool
    {
        return $this->db->fetchOne('SELECT user_id FROM '.self::TABLE.' WHERE user_id = ?', [$userId]) !== false;
    }

    /** Caller owns the active Users row lock and transaction. Uniqueness errors must roll back. */
    public function attach(GoogleIdentity $identity, int $userId, \DateTimeImmutable $now): void
    {
        if (!$this->db->isTransactionActive() || $userId < 1) {
            throw new \LogicException('Identity association requires an owner transaction.');
        }
        $this->db->insert(self::TABLE, [
            'subject_hash' => self::key($identity),
            'user_id' => $userId,
            'linked_at' => $now->getTimestamp(),
        ]);
    }
}
