<?php

declare(strict_types=1);

namespace SymSvel\Module\GoogleLogin\Authorization;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use SymSvel\Module\GoogleLogin\Oidc\GoogleAuthorization;

/** A consumed row retains only hashes and its quota reservation until expiry. */
final readonly class GoogleAttemptStore
{
    private const TABLE = 'symsvel_google_login_attempts';
    private const TTL = 300;

    public function __construct(private Connection $db, #[Autowire('%kernel.secret%')] private string $secret)
    {
        if (strlen($secret) < 16) throw new \InvalidArgumentException('Google Login requires a strong application secret.');
    }

    private function hash(string $scope, string $value): string
    {
        return hash_hmac('sha256', $scope."\0".$value, $this->secret);
    }

    private static function valid(string $value): bool { return preg_match('/^[A-Za-z0-9_-]{43}$/D', $value) === 1; }

    public function start(string $proof, string $configuration, string $clientIp, \DateTimeImmutable $now, string $mode = 'login', ?int $userId = null): ?GoogleAttempt
    {
        if (!self::valid($proof) || !preg_match('/^[a-f0-9]{64}$/D', $configuration) || !filter_var($clientIp, FILTER_VALIDATE_IP)) return null;
        if ($this->db->isTransactionActive()) throw new \LogicException('Start owns its authorization transaction.');
        $attempt = new GoogleAttempt(GoogleAuthorization::generate(), $mode, $userId);
        $stamp = $now->getTimestamp();
        // Normalize equivalent IPv6 spellings. One start / IP / 10 seconds.
        $quota = $this->hash('quota', bin2hex(inet_pton($clientIp)).':'.intdiv($stamp, 10));
        $this->cleanup($now);
        try {
            $this->db->insert(self::TABLE, [
                'state_hash' => $this->hash('state', $attempt->authorization->state),
                'proof_hash' => $this->hash('proof', $proof),
                'configuration_hash' => $configuration,
                'quota_hash' => $quota,
                'nonce' => $attempt->authorization->nonce,
                'pkce_verifier' => $attempt->authorization->pkceVerifier,
                'user_id' => $userId,
                'mode' => $mode,
                'expires_at' => $stamp + self::TTL,
                'consumed_at' => null,
            ]);
            return $attempt;
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    /** Commit single-use consumption BEFORE the remote token exchange. */
    public function consume(string $state, string $proof, string $configuration, \DateTimeImmutable $now, string $mode = 'login', ?int $userId = null): ?GoogleAttempt
    {
        if (!self::valid($state) || !self::valid($proof) || !preg_match('/^[a-f0-9]{64}$/D', $configuration)) return null;
        if ($this->db->isTransactionActive()) throw new \LogicException('Consumption must commit before network exchange.');
        $stamp = $now->getTimestamp();
        $key = $this->hash('state', $state);
        $proofHash = $this->hash('proof', $proof);
        return $this->db->transactional(function () use ($key, $proofHash, $configuration, $stamp, $state, $mode, $userId): ?GoogleAttempt {
            $row = $this->db->fetchAssociative('SELECT * FROM '.self::TABLE.' WHERE state_hash = ?', [$key]);
            if ($row === false || $row['consumed_at'] !== null || (int) $row['expires_at'] <= $stamp
                || !hash_equals($row['proof_hash'], $proofHash) || !hash_equals($row['configuration_hash'], $configuration)
                || $row['mode'] !== $mode || ($row['user_id'] === null ? null : (int) $row['user_id']) !== $userId) return null;
            $attempt = new GoogleAttempt(new GoogleAuthorization($state, $row['nonce'], $row['pkce_verifier']), $mode, $userId);
            $changed = $this->db->executeStatement(
                'UPDATE '.self::TABLE.' SET consumed_at = ?, nonce = NULL, pkce_verifier = NULL WHERE state_hash = ? AND consumed_at IS NULL AND expires_at > ? AND proof_hash = ? AND configuration_hash = ?',
                [$stamp, $key, $stamp, $proofHash, $configuration],
            );
            return $changed === 1 ? $attempt : null;
        });
    }

    /**
     * Bind a successfully consumed login attempt to a verified local identity.
     * Called inside the Users transaction, after the owner and Settings locks.
     * A reference is internal only; the original state remains spent.
     */
    public function bindGrant(string $state, string $configuration, int $userId, string $identityHash, \DateTimeImmutable $now): ?string
    {
        if (!$this->db->isTransactionActive()) throw new \LogicException('Grant binding requires the owner transaction.');
        if (!self::valid($state) || $userId < 1 || !preg_match('/^[a-f0-9]{64}$/D', $identityHash)) return null;
        $key = $this->hash('state', $state);
        $stamp = $now->getTimestamp();
        $changed = $this->db->executeStatement(
            'UPDATE '.self::TABLE.' SET user_id = ?, grant_subject_hash = ?, expires_at = ? WHERE state_hash = ? AND mode = ? AND user_id IS NULL AND grant_subject_hash IS NULL AND consumed_at IS NOT NULL AND expires_at > ? AND configuration_hash = ?',
            [$userId, $identityHash, $stamp + self::TTL, $key, 'login', $stamp, $configuration],
        );
        return $changed === 1 ? $key : null;
    }

    /** Caller holds the active account and Settings locks. */
    public function grantIdentity(string $reference, int $userId, string $configuration, \DateTimeImmutable $now): ?string
    {
        if (!$this->db->isTransactionActive()) throw new \LogicException('Grant verification requires the owner transaction.');
        if ($userId < 1 || !preg_match('/^[a-f0-9]{64}$/D', $reference)) return null;
        $sql = 'SELECT grant_subject_hash FROM '.self::TABLE.' WHERE state_hash = ? AND user_id = ? AND mode = ? AND consumed_at IS NOT NULL AND expires_at > ? AND configuration_hash = ?';
        if (!$this->db->getDatabasePlatform() instanceof SQLitePlatform) $sql .= ' FOR UPDATE';
        $value = $this->db->fetchOne($sql, [$reference, $userId, 'login', $now->getTimestamp(), $configuration]);
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) ? $value : null;
    }

    /** Complete a spent link exactly once, under the verified local account lock. */
    public function finishLink(string $state, string $proof, string $configuration, int $userId, string $identityHash, \DateTimeImmutable $now): bool
    {
        if (!$this->db->isTransactionActive()) throw new \LogicException('Link completion requires the owner transaction.');
        if (!self::valid($state) || !self::valid($proof) || $userId < 1 || !preg_match('/^[a-f0-9]{64}$/D', $identityHash)) return false;
        return $this->db->executeStatement(
            'UPDATE '.self::TABLE.' SET grant_subject_hash = ? WHERE state_hash = ? AND proof_hash = ? AND configuration_hash = ? AND user_id = ? AND mode = ? AND consumed_at IS NOT NULL AND grant_subject_hash IS NULL AND expires_at > ?',
            [$identityHash, $this->hash('state', $state), $this->hash('proof', $proof), $configuration, $userId, 'link', $now->getTimestamp()],
        ) === 1;
    }

    /** Opportunistic bounded cleanup; no scheduled task or unbounded DELETE. */
    public function cleanup(\DateTimeImmutable $now, int $limit = 100): int
    {
        if ($limit < 1 || $limit > 1000) throw new \InvalidArgumentException('Invalid cleanup batch.');
        $stamp = $now->getTimestamp();
        $query = $this->db->createQueryBuilder()->select('state_hash')->from(self::TABLE)
            ->where('expires_at <= :now')->setParameter('now', $stamp)
            ->orderBy('expires_at', 'ASC')->addOrderBy('state_hash', 'ASC')->setMaxResults($limit);
        $count = 0;
        foreach ($query->executeQuery()->fetchFirstColumn() as $key) {
            $count += $this->db->executeStatement('DELETE FROM '.self::TABLE.' WHERE state_hash = ? AND expires_at <= ?', [$key, $stamp]);
        }
        return $count;
    }
}
