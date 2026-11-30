<?php

declare(strict_types=1);

namespace SymSvel\Module\GoogleLogin\Tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use SymSvel\Tooling\Module\ModuleManifest;
use SymSvel\Tooling\Module\ModuleMigrationCatalog;
use SymSvel\Tooling\Module\ModuleMigrationCompiler;
use SymSvel\Tooling\Module\ModuleMigrationExecutor;
use SymSvel\Tooling\Module\ModuleMigrationRegistry;
use SymSvel\Tooling\Module\ModuleMigrationRemovalExecutor;
use SymSvel\Tooling\Module\ModuleMigrationRemovalPlan;
use SymSvel\Tooling\Module\ModuleRemovalConfirmation;
use SymSvel\Tooling\Module\ModuleTableOwnership;
use Symfony\Component\Process\Process;

/** Real compiled migrations, Doctrine console and Tooling SQL recovery boundary. */
final class GoogleNativeRemovalTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $probe = new Process(['sqlite3', '--version']);
        try {
            $probe->mustRun();
        } catch (\Throwable $failure) {
            if (getenv('CI')) {
                throw $failure;
            }
            self::markTestSkipped('The native SQLite backup requires sqlite3.');
        }

        $source = dirname(__DIR__, 3);
        $this->root = sys_get_temp_dir().'/symsvel-google-native-removal-'.bin2hex(random_bytes(8));
        mkdir($this->root.'/bin', 0700, true);
        $module = $this->root.'/modules/google-login';
        // Mirror the real, validated manifest instead of maintaining a second scope list.
        $manifest = (new ModuleManifest())->read($source);
        foreach (['Migration', ...array_values($manifest['components']), ...array_values($manifest['documentation'])] as $directory) {
            mkdir($module.'/'.$directory, 0700, true);
        }
        copy($source.'/module.json', $module.'/module.json');
        foreach (glob($source.'/Migration/Version*.php') ?: [] as $path) {
            copy($path, $module.'/Migration/'.basename($path));
        }
        // Only dependency manifests and retained SQL tables are fixtures.
        // Google sources, compiler, command, execution and backup are real.
        foreach (['settings', 'auth', 'users'] as $slug) {
            $directory = $this->root.'/modules/'.$slug;
            mkdir($directory.'/back', 0700, true);
            mkdir($directory.'/docs/dev', 0700, true);
            file_put_contents($directory.'/module.json', json_encode([
                'schema' => 1, 'name' => ucfirst($slug), 'dependencies' => [],
                'components' => ['back' => 'back'], 'documentation' => ['dev' => 'docs/dev'],
                'extensions' => [], 'tables' => $slug === 'auth' ? [] : ['symsvel_'.$slug],
            ], JSON_THROW_ON_ERROR));
        }
        $console = <<<'PHP'
<?php
declare(strict_types=1);
require __AUTOLOAD__;
$root = dirname(__DIR__);
$db = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $root.'/database.sqlite']);
$db->executeStatement('PRAGMA foreign_keys = ON');
$config = new \Doctrine\Migrations\Configuration\Migration\ConfigurationArray([
    'migrations_paths' => ['DoctrineMigrations' => $root.'/migrations'],
    'table_storage' => ['table_name' => 'doctrine_migration_versions'],
]);
$factory = \Doctrine\Migrations\DependencyFactory::fromConnection(
    $config, new \Doctrine\Migrations\Configuration\Connection\ExistingConnection($db)
);
$app = new \Symfony\Component\Console\Application();
$app->addCommand(new \Doctrine\Migrations\Tools\Console\Command\ExecuteCommand($factory, 'doctrine:migrations:execute'));
$app->run();
PHP;
        file_put_contents($this->root.'/bin/console', str_replace('__AUTOLOAD__', var_export($source.'/vendor/autoload.php', true), $console));

        $db = $this->connection();
        try {
            $db->executeStatement('CREATE TABLE symsvel_users (id INTEGER PRIMARY KEY, email VARCHAR(190) NOT NULL)');
            $db->executeStatement('CREATE TABLE symsvel_settings (setting_key VARCHAR(190) PRIMARY KEY, value TEXT NULL)');
            $db->insert('symsvel_users', ['id' => 7, 'email' => 'retained@example.test']);
            $db->insert('symsvel_settings', ['setting_key' => 'google-login.enabled', 'value' => '0']);
        } finally {
            $db->close();
        }
        $compiled = [];
        foreach ((new ModuleMigrationCatalog())->discover($this->root) as $sourceMigration) {
            $compiled[] = (new ModuleMigrationCompiler())->compile($this->root, [$sourceMigration]);
        }
        self::assertCount(4, $compiled);
        (new ModuleMigrationExecutor())->install($this->root, $this->root, $compiled, [], new ModuleMigrationRegistry());
        self::assertCount(4, (new ModuleMigrationRegistry())->read($this->root));
    }

    protected function tearDown(): void
    {
        if (!isset($this->root) || !is_dir($this->root)) return;
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    private function connection(): Connection
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->root.'/database.sqlite']);
        $db->executeStatement('PRAGMA foreign_keys = ON');
        return $db;
    }

    private function removal(): void
    {
        $plan = (new ModuleMigrationRemovalPlan())->plan($this->root, 'google-login');
        self::assertSame([
            'DoctrineMigrations\\Version20261130100001',
            'DoctrineMigrations\\Version20261129112001',
            'DoctrineMigrations\\Version20261129104001',
            'DoctrineMigrations\\Version20261129103901',
        ], $plan['versions']);
        $plan['tables'] = (new ModuleTableOwnership())->tables($this->root, $plan['modules']);
        $confirmation = (new ModuleRemovalConfirmation())->fingerprint($this->root, $plan);
        (new ModuleMigrationRemovalExecutor())->run(
            $this->root, $this->root, 'sqlite://'.$this->root.'/database.sqlite', 'google-login', false, $confirmation,
        );
    }

    public function testRemainingAssociationBlocksRealDoctrineRemovalAndRestoresSql(): void
    {
        $db = $this->connection();
        try {
            $db->insert('symsvel_google_login_identities', ['subject_hash' => str_repeat('a', 64), 'user_id' => 7, 'linked_at' => 1]);
        } finally {
            $db->close();
        }
        $this->assertRefused('unlink all Google accounts', 1, '0');
    }

    public function testEnabledProviderBlocksRealDoctrineRemovalAndRestoresSql(): void
    {
        $db = $this->connection();
        try {
            $db->update('symsvel_settings', ['value' => '1'], ['setting_key' => 'google-login.enabled']);
        } finally {
            $db->close();
        }
        $this->assertRefused('disable Google Login', 0, '1');
    }

    private function assertRefused(string $reason, int $associations, string $enabled): void
    {
        $registry = new ModuleMigrationRegistry();
        $receipts = $registry->read($this->root);
        $files = array_map(static fn (string $file): string => hash_file('sha256', $file), glob($this->root.'/migrations/*.php') ?: []);
        try {
            $this->removal();
            self::fail('Removal guard was ignored by the native executor.');
        } catch (\RuntimeException $failure) {
            self::assertStringContainsString('SQL restored', $failure->getMessage());
            self::assertNotNull($failure->getPrevious());
            self::assertStringContainsString('Doctrine down DoctrineMigrations\\Version20261130100001', $failure->getPrevious()->getMessage());
            self::assertStringContainsString($reason, $failure->getPrevious()->getMessage());
        }
        self::assertSame($receipts, $registry->read($this->root));
        self::assertSame($files, array_map(static fn (string $file): string => hash_file('sha256', $file), glob($this->root.'/migrations/*.php') ?: []));
        $journal = json_decode((string) file_get_contents($this->root.'/.symsvel/module-removal-recovery.json'), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame('sql_restored', $journal['state']);
        self::assertFileExists($journal['backup']['path']);
        $db = $this->connection();
        try {
            self::assertSame(4, (int) $db->fetchOne('SELECT COUNT(*) FROM doctrine_migration_versions'));
            self::assertSame($associations, (int) $db->fetchOne('SELECT COUNT(*) FROM symsvel_google_login_identities'));
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM symsvel_google_login_attempts'));
            self::assertSame($enabled, $db->fetchOne('SELECT value FROM symsvel_settings'));
            self::assertSame('retained@example.test', $db->fetchOne('SELECT email FROM symsvel_users'));
        } finally {
            $db->close();
        }
    }

    public function testEmptyDisabledProviderRemovesAllFourMigrationsAndKeepsNativeData(): void
    {
        $this->removal();
        self::assertSame([], (new ModuleMigrationRegistry())->read($this->root));
        self::assertSame([], glob($this->root.'/migrations/*.php') ?: []);
        self::assertFileDoesNotExist($this->root.'/.symsvel/module-removal-recovery.json');
        self::assertSame([], glob($this->root.'/.symsvel/.module-backup-*') ?: []);
        $db = $this->connection();
        try {
            self::assertFalse($db->createSchemaManager()->tablesExist(['symsvel_google_login_identities']));
            self::assertFalse($db->createSchemaManager()->tablesExist(['symsvel_google_login_attempts']));
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM doctrine_migration_versions'));
            self::assertSame('0', $db->fetchOne('SELECT value FROM symsvel_settings'));
            self::assertSame('retained@example.test', $db->fetchOne('SELECT email FROM symsvel_users'));
        } finally {
            $db->close();
        }
    }
}
