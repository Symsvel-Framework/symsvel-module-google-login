<?php

declare(strict_types=1);

namespace SymSvel\Module\GoogleLogin\Tests\Support;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

/** Disposable CI database per test; never reads the application DATABASE_URL. */
final class IsolatedDatabase
{
    private function __construct(
        public readonly Connection $connection,
        private readonly ?Connection $admin = null,
        private readonly ?string $name = null,
    ) {}

    public static function open(): self
    {
        $engine = getenv('SYMSVEL_GOOGLE_TEST_DB');
        if ($engine === false || $engine === 'sqlite') {
            $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
            $db->executeStatement('PRAGMA foreign_keys = ON');
            return new self($db);
        }
        if (!in_array($engine, ['postgresql', 'mysql', 'mariadb'], true)) {
            throw new \InvalidArgumentException('Unsupported Google Login test database.');
        }
        $pg = $engine === 'postgresql';
        $params = [
            'driver' => $pg ? 'pdo_pgsql' : 'pdo_mysql',
            'host' => '127.0.0.1',
            'port' => $pg ? 5432 : 3306,
            'user' => $pg ? 'postgres' : 'root',
            'password' => 'symsvel-ci-fixture-only',
            'dbname' => $pg ? 'postgres' : 'mysql',
        ];
        if (!$pg) $params['charset'] = 'utf8mb4';
        $admin = DriverManager::getConnection($params);
        $name = 'symsvel_google_test_'.bin2hex(random_bytes(8));
        $created = false;
        $db = null;
        try {
            $server = (string) $admin->fetchOne('SELECT VERSION()');
            if (($pg && !str_contains($server, 'PostgreSQL')) ||
                (!$pg && (stripos($server, 'MariaDB') !== false) !== ($engine === 'mariadb'))) {
                throw new \LogicException('CI connected to an unexpected database engine.');
            }
            $admin->executeStatement('CREATE DATABASE '.$name);
            $created = true;
            $db = DriverManager::getConnection(array_replace($params, ['dbname' => $name]));
            $db->executeStatement($pg ? "SET TIME ZONE 'UTC'" : "SET time_zone = '+00:00'");
            return new self($db, $admin, $name);
        } catch (\Throwable $failure) {
            $db?->close();
            try {
                if ($created) $admin->executeStatement('DROP DATABASE '.$name);
            } finally {
                $admin->close();
            }
            throw $failure;
        }
    }

    public function close(): void
    {
        $this->connection->close();
        if ($this->admin !== null && $this->name !== null) {
            try {
                $this->admin->executeStatement('DROP DATABASE '.$this->name);
            } finally {
                $this->admin->close();
            }
        }
    }
}
