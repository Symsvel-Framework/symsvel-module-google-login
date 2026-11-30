<?php

declare(strict_types=1);

namespace SymSvel\Module\GoogleLogin\Tests\Integration;

use SymSvel\Module\GoogleLogin\Tests\Support\IsolatedDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\GoogleLogin\Authorization\GoogleAttemptStore;
use DoctrineMigrations\Version20261129103901;

final class GoogleAttemptStoreTest extends TestCase
{
    private Connection $db;
    private ?IsolatedDatabase $database = null;
    private GoogleAttemptStore $store;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->database = IsolatedDatabase::open();
        $this->db = $this->database->connection;
        require_once dirname(__DIR__, 3).'/Migration/Version20261129103901.php';
        $schema = new Schema();
        (new Version20261129103901($this->db, new \Psr\Log\NullLogger()))->up($schema);
        foreach ($schema->toSql($this->db->getDatabasePlatform()) as $sql) $this->db->executeStatement($sql);
        $this->store = new GoogleAttemptStore($this->db, str_repeat('s', 32));
        $this->now = new \DateTimeImmutable('2026-11-29T09:39:00Z');
    }

    protected function tearDown(): void
    {
        $this->database?->close();
    }

    public function testBindingQuotaAndIrreversibleConsumption(): void
    {
        $proof = str_repeat('p', 43); $config = str_repeat('a', 64);
        $attempt = $this->store->start($proof, $config, '127.0.0.1', $this->now);
        self::assertNotNull($attempt);
        $state = $attempt->authorization->state;
        self::assertNull($this->store->start($proof, $config, '127.0.0.1', $this->now));
        self::assertNull($this->store->consume($state, str_repeat('q', 43), $config, $this->now));
        self::assertNull($this->store->consume($state, $proof, str_repeat('b', 64), $this->now));
        self::assertNull($this->store->consume($state, $proof, $config, $this->now, 'link', 7));
        self::assertEquals($attempt, $this->store->consume($state, $proof, $config, $this->now));
        self::assertNull($this->store->consume($state, $proof, $config, $this->now));
        self::assertNull($this->store->start($proof, $config, '127.0.0.1', $this->now));
        $row = $this->db->fetchAssociative('SELECT * FROM symsvel_google_login_attempts');
        self::assertNotSame($state, $row['state_hash']);
        self::assertNotSame($proof, $row['proof_hash']);
        self::assertNull($row['nonce']);
        self::assertNull($row['pkce_verifier']);
        self::assertFalse($this->db->isTransactionActive());
    }

    public function testExpiryLinkBindingAndBoundedCleanup(): void
    {
        $proof = str_repeat('p', 43); $config = str_repeat('a', 64);
        $attempt = $this->store->start($proof, $config, '::1', $this->now, 'link', 7);
        self::assertNotNull($attempt);
        self::assertNull($this->store->start($proof, $config, '0:0:0:0:0:0:0:1', $this->now));
        $state = $attempt->authorization->state;
        self::assertNull($this->store->consume($state, $proof, $config, $this->now, 'link', 8));
        self::assertNull($this->store->consume($state, $proof, $config, $this->now));
        self::assertNotNull($this->store->start($proof, $config, '127.0.0.1', $this->now));
        $later = $this->now->modify('+300 seconds');
        self::assertNull($this->store->consume($state, $proof, $config, $later, 'link', 7));
        self::assertSame(1, $this->store->cleanup($later, 1));
        self::assertSame(1, $this->store->cleanup($later, 1));
        self::assertSame(0, $this->store->cleanup($later));
    }
}
