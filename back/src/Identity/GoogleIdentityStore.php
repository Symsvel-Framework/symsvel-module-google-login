<?php

declare(strict_types=1);

namespace SymSvel\Module\GoogleLogin\Identity;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use SymSvel\Module\GoogleLogin\Oidc\GoogleIdentity;

/** The module stores only a deterministic digest of the verified Google sub, never email or tokens. */
final readonly class GoogleIdentityStore
{
    private const TABLE = 'symsvel_google_login_identities';

    public function __construct(private Connection $db) {}

    public static function key(GoogleIdentity $identity): string
    {
        // Google sub is case-sensitive, independent of database collation.
        return hash('sha256', "google\0".$identity->subject);
    }

    public function owner(GoogleIdentity $identity, bool $lock = false): ?int
    {
        return $this->ownerByHash(self::key($identity), $lock);
    }

    public function ownerByHash(string $hash, bool $lock = false): ?int
    {
        if ($lock && !$this->db->isTransactionActive()) throw new \LogicException('Identity lock requires a transaction.');
        $sql = 'SELECT user_id FROM '.self::TABLE.' WHERE subject_hash = ?';
        if ($lock && !$this->db->getDatabasePlatform() instanceof SQLitePlatform) $sql .= ' FOR UPDATE';
        $id = $this->db->fetchOne($sql, [$hash]);
        return $id === false ? null : (int) $id;
    }

    public function hasIdentity(int $userId, bool $lock = false): bool
    {
        if ($lock && !$this->db->isTransactionActive()) throw new \LogicException('Identity lock requires a transaction.');
        $sql = 'SELECT user_id FROM '.self::TABLE.' WHERE user_id = ?';
        if ($lock && !$this->db->getDatabasePlatform() instanceof SQLitePlatform) $sql .= ' FOR UPDATE';
        return $this->db->fetchOne($sql, [$userId]) !== false;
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
