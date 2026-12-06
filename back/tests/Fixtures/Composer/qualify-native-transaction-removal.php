<?php

declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use SymSvel\Tooling\Composer\ComposerTransactionRunner;
use SymSvel\Tooling\Module\ModuleMigrationRegistry;

$root = realpath($argv[1] ?? '');
$source = realpath(dirname(__DIR__, 4));
if ($root === false || $source === false || basename($root) !== 'backend' ||
    !is_link($root.'/vendor/symsvel-framework/module-google-login') ||
    realpath($root.'/vendor/symsvel-framework/module-google-login') !== $source ||
    getenv('APP_ENV') !== 'test' ||
    getenv('DATABASE_URL') !== 'sqlite:///'.$root.'/var/qualification.sqlite' ||
    !is_file($root.'/var/qualification.sqlite') ||
    !is_file(dirname($root).'/app/package.json') ||
    trim((string) file_get_contents($root.'/.env.local')) !== 'DATABASE_URL="'.getenv('DATABASE_URL').'"') {
    throw new RuntimeException('An isolated installed qualification workspace is required.');
}
require $root.'/vendor/autoload.php';

function ensure(bool $ok, string $reason): void
{
    if (!$ok) {
        throw new RuntimeException($reason);
    }
}

$workspace = dirname($root);
$registry = new ModuleMigrationRegistry();
$receipts = $registry->read($workspace);
$google = array_filter($receipts, static fn (string $key): bool => str_starts_with($key, 'google-login/'), ARRAY_FILTER_USE_KEY);
ensure(count($google) === 4, 'Expected four native Google migration receipts.');
$retainedReceipts = array_diff_key($receipts, $google);
$svelte = json_decode((string) file_get_contents($root.'/.symsvel/svelte-files.json'), true, 32, JSON_THROW_ON_ERROR);
$googleFiles = array_filter($svelte, static fn (string $path): bool => str_contains($path, '/google-login/'), ARRAY_FILTER_USE_KEY);
$retainedFiles = array_diff_key($svelte, $googleFiles);
ensure(count($googleFiles) > 10 && count($retainedFiles) > 0, 'Missing native App ownership witnesses.');

$db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $root.'/var/qualification.sqlite']);
$db->executeStatement('PRAGMA foreign_keys = ON');
try {
    $user = $db->fetchAssociative('SELECT * FROM symsvel_users WHERE email = ?', ['retained@example.test']);
    ensure($user !== false, 'Missing retained fixture user.');
    ensure((int) $db->fetchOne('SELECT COUNT(*) FROM symsvel_google_login_identities') === 1, 'Missing synthetic association from refusal test.');
    ensure($db->fetchOne('SELECT value FROM symsvel_settings WHERE setting_key = ?', ['google-login.enabled']) === '0', 'Provider must already be disabled.');
    // Remove only the synthetic test association, not a real user link.
    $db->delete('symsvel_google_login_identities', ['user_id' => $user['id']]);
    ensure((int) $db->fetchOne('SELECT COUNT(*) FROM symsvel_google_login_identities') === 0, 'Association remains.');
    $versions = $db->fetchFirstColumn('SELECT version FROM doctrine_migration_versions ORDER BY version');
    $removedVersions = array_column($google, 'doctrine');
    $retainedVersions = array_values(array_diff($versions, $removedVersions));
} finally {
    $db->close();
}

// Explicit fixture-only representation of the Flex registration boundary.
$bundlePath = $root.'/config/bundles.php';
$bundles = require $bundlePath;
$googleBundle = 'SymSvel\\Module\\GoogleLogin\\GoogleLoginBundle';
ensure(isset($bundles[$googleBundle]), 'Missing original Google fixture bundle.');
unset($bundles[$googleBundle]);
$configuration = "<?php\n\n\$bundles = ".var_export($bundles, true).";\n"
    .'$native = require dirname(__DIR__).\'/.symsvel/bundles.php\';'."\n"
    .'if (in_array('.var_export($googleBundle, true).', $native, true)) {'."\n"
    .'    $bundles['.var_export($googleBundle, true)."] = ['all' => true];\n}\nreturn \$bundles;\n";
ensure(file_put_contents($bundlePath, $configuration) !== false, 'Could not prepare fixture bundle registration.');
$manifest = json_decode((string) file_get_contents($root.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
ensure(($manifest['scripts']['auto-scripts'] ?? null) === [
    'cache:clear' => 'symfony-cmd', 'assets:install %PUBLIC_DIR%' => 'symfony-cmd',
], 'Unexpected Back auto-scripts.');
// Equivalent Symfony console commands without the disabled Flex plugin.
$manifest['scripts']['auto-scripts'] = [
    '@php bin/console cache:clear --no-interaction',
    '@php bin/console assets:install public --no-interaction',
];
ensure(file_put_contents($root.'/composer.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n") !== false, 'Could not prepare fixture scripts.');

(new ComposerTransactionRunner())->run($root, ['remove', 'symsvel-framework/module-google-login', '--no-interaction'], static function (string $message): void {
    echo $message;
});
clearstatcache();

ensure(!file_exists($root.'/vendor/symsvel-framework/module-google-login') && !is_link($root.'/vendor/symsvel-framework/module-google-login'), 'Google Composer package remains.');
$lock = json_decode((string) file_get_contents($root.'/composer.lock'), true, 32, JSON_THROW_ON_ERROR);
ensure(!in_array('symsvel-framework/module-google-login', array_column($lock['packages'], 'name'), true), 'Google remains locked.');
ensure($registry->read($workspace) === $retainedReceipts, 'Unexpected native migration receipts after removal.');
foreach ($google as $receipt) {
    ensure(!is_file($root.'/migrations/'.substr($receipt['doctrine'], strlen('DoctrineMigrations\\')).'.php'), 'Google compiled migration remains.');
}
ensure(!is_file($root.'/config/routes/google-login.yaml'), 'Google route import remains.');
ensure(!in_array($googleBundle, require $root.'/.symsvel/bundles.php', true), 'Google bundle remains mapped.');
$next = json_decode((string) file_get_contents($root.'/.symsvel/svelte-files.json'), true, 32, JSON_THROW_ON_ERROR);
ensure($next === $retainedFiles, 'Unexpected retained Svelte ownership inventory.');
foreach ($googleFiles as $path => $hash) {
    ensure(!file_exists($workspace.'/'.$path), 'Managed Google resource remains: '.$path);
}
foreach ($retainedFiles as $path => $hash) {
    ensure(is_file($workspace.'/'.$path) && hash_file('sha256', $workspace.'/'.$path) === $hash, 'Retained resource changed: '.$path);
}
$translations = json_decode((string) file_get_contents($root.'/.symsvel/translation-sources.json'), true, 32, JSON_THROW_ON_ERROR);
ensure(!in_array('google-login', array_column($translations['entries'], 'module'), true), 'Google translation source remains.');
ensure(!is_file($workspace.'/.symsvel/migration-recovery.json'), 'Unexpected recovery journal.');

$db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $root.'/var/qualification.sqlite']);
try {
    $schema = $db->createSchemaManager();
    ensure(!$schema->tablesExist(['symsvel_google_login_identities']) && !$schema->tablesExist(['symsvel_google_login_attempts']), 'Google tables remain.');
    ensure($db->fetchFirstColumn('SELECT version FROM doctrine_migration_versions ORDER BY version') === $retainedVersions, 'Unexpected Doctrine metadata after removal.');
    ensure((int) $db->fetchOne("SELECT COUNT(*) FROM symsvel_settings WHERE setting_key LIKE 'google-login.%'") === 0, 'Google settings remain.');
    ensure($db->fetchAssociative('SELECT * FROM symsvel_users WHERE id = ?', [$user['id']]) === $user, 'Retained user changed.');
} finally {
    $db->close();
}
echo "Native Composer removal completed; Google package, migrations, settings, routes and App resources removed; retained user and module resources preserved.\n";
