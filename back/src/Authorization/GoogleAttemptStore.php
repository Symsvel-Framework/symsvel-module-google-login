<?php

declare(strict_types=1);

namespace SymSvel\Module\GoogleLogin\Authorization;

use Doctrine\DBAL\Connection;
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
