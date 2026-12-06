<?php

declare(strict_types=1);

namespace SymSvel\Module\GoogleLogin\Tests\Integration;

use Doctrine\DBAL\Connection;
use SymSvel\Module\GoogleLogin\Tests\Support\IsolatedDatabase;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\AbortMigration;
use DoctrineMigrations\Version20261130100001;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use SymSvel\Tooling\Module\ModuleMigrationCompiler;

/** Exercise the real Tooling compiler, not just the source migration. */
final class GoogleRemovalGuardTest extends TestCase
{
    private Connection $db;
    private ?IsolatedDatabase $database = null;

    public static function setUpBeforeClass(): void
    {
        $root = sys_get_temp_dir().'/symsvel-google-removal-'.bin2hex(random_bytes(8));
        $source = dirname(__DIR__, 3).'/Migration/Version20261130100001.php';
        mkdir($root, 0700);
        try {
            $compiled = (new ModuleMigrationCompiler())->compile($root, [[
                'module' => 'google-login', 'name' => basename($source), 'path' => $source,
                'sha256' => hash_file('sha256', $source),
            ]]);
            self::assertNotNull($compiled);
            require_once $compiled['path'];
        } finally {
            foreach (glob($root.'/migrations/*.php') ?: [] as $file) unlink($file);
            if (is_dir($root.'/migrations')) rmdir($root.'/migrations');
            rmdir($root);
        }
    }

    protected function setUp(): void
    {
        $this->database = IsolatedDatabase::open();
        $this->db = $this->database->connection;
        $this->db->executeStatement('CREATE TABLE symsvel_google_login_identities (user_id INTEGER PRIMARY KEY, subject_hash VARCHAR(64) NOT NULL)');
        $this->db->executeStatement('CREATE TABLE symsvel_settings (setting_key VARCHAR(190) PRIMARY KEY, value TEXT NULL)');
    }

    protected function tearDown(): void
    {
        $this->database?->close();
    }

    private function migration(): Version20261130100001
    {
        return new Version20261130100001($this->db, new NullLogger());
    }

    private function enabled(?string $value): void
    {
        $this->db->insert('symsvel_settings', ['setting_key' => 'google-login.enabled', 'value' => $value]);
    }

    public function testCompiledGuardRejectsAnyRemainingAssociationEvenWhenDisabled(): void
    {
        $this->enabled('0');
        $this->db->insert('symsvel_google_login_identities', ['user_id' => 7, 'subject_hash' => str_repeat('a', 64)]);
        $migration = $this->migration();
        try {
            $migration->down(new Schema());
            self::fail('Removal with an association accepted.');
        } catch (AbortMigration $failure) {
            self::assertStringContainsString('unlink all Google accounts', $failure->getMessage());
        }
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_google_login_identities'));
        self::assertSame([], $migration->getSql());
    }

    public function testCompiledGuardRejectsEnabledProviderWithoutAssociations(): void
    {
        $this->enabled('1');
        $this->expectException(AbortMigration::class);
        $this->expectExceptionMessage('disable Google Login');
        $this->migration()->down(new Schema());
    }

    public function testCompiledGuardRejectsInvalidSetting(): void
    {
        $this->enabled(null);
        $this->expectException(AbortMigration::class);
        $this->migration()->down(new Schema());
    }

    public function testCompiledGuardAllowsEmptyDisabledProviderAndDoesNotChangeSchema(): void
    {
        $this->enabled('0');
        $migration = $this->migration();
        $migration->up(new Schema());
        $migration->down(new Schema());
        self::assertSame([], $migration->getSql());
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_google_login_identities'));
        self::assertSame('0', $this->db->fetchOne('SELECT value FROM symsvel_settings WHERE setting_key = ?', ['google-login.enabled']));
    }

    public function testCompiledGuardAllowsRollbackBeforeInitialSettingsSync(): void
    {
        $migration = $this->migration();
        $migration->down(new Schema());
        self::assertSame([], $migration->getSql());
    }
}
