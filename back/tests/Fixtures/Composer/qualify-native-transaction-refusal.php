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
    throw new RuntimeException('The isolated installed qualification workspace is required.');
}

require $root.'/vendor/autoload.php';
$workspace = dirname($root);
$registry = new ModuleMigrationRegistry();
$receipts = $registry->read($workspace);
$google = array_filter($receipts, static fn (string $key): bool => str_starts_with($key, 'google-login/'), ARRAY_FILTER_USE_KEY);
if (count($google) !== 4) {
    throw new RuntimeException('Expected four native Google receipts in the workspace registry.');
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function fixtureDb(string $root): \Doctrine\DBAL\Connection
{
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $root.'/var/qualification.sqlite']);
    $db->executeStatement('PRAGMA foreign_keys = ON');
    return $db;
}

function snapshot(string $root, array $google): array
{
    $paths = [
        $root.'/composer.json',
        $root.'/composer.lock',
        $root.'/config/bundles.php',
        $root.'/config/routes/google-login.yaml',
        $root.'/.symsvel/bundles.php',
        $root.'/.symsvel/svelte-files.json',
        $root.'/.symsvel/translation-sources.json',
        dirname($root).'/app/src/routes/google-login/callback/+page.svelte',
        dirname($root).'/app/src/lib/modules/google-login/google-mark.png',
        dirname($root).'/app/src/lib/modules/google-login/google-sans-latin-500-normal.woff2',
        dirname($root).'/app/src/lib/translations/google-login/en.ts',
        dirname($root).'/app/src/lib/translations/google-login/fr.ts',
        dirname($root).'/bo/src/lib/translations/google-login/en.ts',
        dirname($root).'/bo/src/lib/translations/google-login/fr.ts',
    ];
    foreach ($google as $receipt) {
        $paths[] = $root.'/migrations/'.substr($receipt['doctrine'], strlen('DoctrineMigrations\\')).'.php';
    }
    $result = [];
    foreach ($paths as $path) {
        check(is_file($path), 'Missing rollback witness: '.$path);
        $result[$path] = hash_file('sha256', $path);
    }
    return $result;
}

$db = fixtureDb($root);
try {
    $db->insert('symsvel_users', [
        'email' => 'retained@example.test',
        'password_hash' => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
        'enabled' => 1,
        'created_at' => '2026-01-01 00:00:00',
    ]);
    $owner = (int) $db->lastInsertId();
    check($owner > 0, 'Missing fixture owner');
} finally {
    $db->close();
}

foreach ([['1', false, 'disable Google Login'], ['0', true, 'unlink all Google accounts']] as [$enabled, $linked, $reason]) {
    $db = fixtureDb($root);
    try {
        $db->update('symsvel_settings', ['value' => $enabled], ['setting_key' => 'google-login.enabled']);
        if ($linked) {
            $db->insert('symsvel_google_login_identities', ['subject_hash' => str_repeat('a', 64), 'user_id' => $owner, 'linked_at' => 1]);
        }
        $metadata = $db->fetchFirstColumn('SELECT version FROM doctrine_migration_versions ORDER BY version');
    } finally {
        $db->close();
    }

    $files = snapshot($root, $google);
    try {
        (new ComposerTransactionRunner())->run($root, ['remove', 'symsvel-framework/module-google-login', '--no-interaction'], static function (string $message): void {
            echo $message;
        });
        throw new LogicException('Native Composer transaction unexpectedly accepted removal.');
    } catch (RuntimeException $failure) {
        check(str_contains($failure->getMessage(), 'Composer operation cancelled and dependencies restored'), 'Native rollback not verified: '.$failure->getMessage());
        check(str_contains($failure->getMessage(), 'Version20261130100001'), 'Expected Google removal guard to abort first.');
        check(str_contains($failure->getMessage(), $reason), 'Unexpected refusal reason: '.$failure->getMessage());
    }
    clearstatcache();
    check($registry->read($workspace) === $receipts, 'Migration receipts changed during refusal.');
    check(snapshot($root, $google) === $files, 'Managed files changed during refusal.');
    check(realpath($root.'/vendor/symsvel-framework/module-google-login') === $source, 'Google package no longer installed.');
    check(!is_file($workspace.'/.symsvel/migration-recovery.json'), 'Unexpected migration recovery journal.');
    check(!is_file($workspace.'/.symsvel/module-removal-recovery.json'), 'Unexpected removal recovery journal.');

    $db = fixtureDb($root);
    try {
        check($db->fetchFirstColumn('SELECT version FROM doctrine_migration_versions ORDER BY version') === $metadata, 'Doctrine metadata changed.');
        check($db->fetchOne('SELECT value FROM symsvel_settings WHERE setting_key = ?', ['google-login.enabled']) === $enabled, 'Provider setting not restored.');
        check((int) $db->fetchOne('SELECT COUNT(*) FROM symsvel_google_login_identities') === ($linked ? 1 : 0), 'Associations changed.');
        check($db->fetchOne('SELECT email FROM symsvel_users WHERE id = ?', [$owner]) === 'retained@example.test', 'Native user changed.');
    } finally {
        $db->close();
    }
}

echo "Native Composer transaction refused both unsafe Google removals and restored SQL, receipts and managed files.\n";
