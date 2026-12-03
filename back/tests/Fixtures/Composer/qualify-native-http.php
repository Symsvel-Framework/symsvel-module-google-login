<?php

declare(strict_types=1);

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use SymSvel\Tooling\Module\ModuleMigrationRegistry;

// Exercise the real kernel only against the disposable installed Back.
$root = realpath($argv[1] ?? '');
if ($root === false || !is_file($root.'/vendor/autoload.php') ||
    !is_link($root.'/vendor/symsvel-framework/module-google-login') ||
    realpath($root.'/vendor/symsvel-framework/module-google-login') !== realpath(dirname(__DIR__, 4)) ||
    getenv('APP_ENV') !== 'test' ||
    getenv('DATABASE_URL') !== 'sqlite:///'.$root.'/var/qualification.sqlite' ||
    !is_file($root.'/var/qualification.sqlite') ||
    getenv('SYMSVEL_APP_ORIGIN') !== 'https://app.qualification.test') {
    throw new RuntimeException('An isolated migrated Back qualification database is required.');
}
require $root.'/vendor/autoload.php';
(new \Symfony\Component\Dotenv\Dotenv())->bootEnv($root.'/.env');
$kernel = new \App\Kernel('test', false);

function requireCondition(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function checkResponse(\App\Kernel $kernel, string $path, string $origin, string $body, int $status, array $expected): void
{
    $request = Request::create(
        'https://api.qualification.test'.$path,
        'POST',
        [],
        [],
        [],
        ['HTTP_ORIGIN' => $origin, 'CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => '127.0.0.1'],
        $body,
    );
    $response = $kernel->handle($request, HttpKernelInterface::MAIN_REQUEST, false);
    try {
        requireCondition($response->getStatusCode() === $status, $path.' unexpected HTTP status '.$response->getStatusCode());
        $payload = json_decode((string) $response->getContent(), true, 8, JSON_THROW_ON_ERROR);
        // Core adds the native maintenance snapshot to every API JSON object
        // after Settings has confirmed the functional state.
        requireCondition($response->headers->get('X-SymSvel-Maintenance') === 'false', $path.' missing inactive maintenance header');
        requireCondition($payload === ['maintenance' => false] + $expected, $path.' unexpected JSON response: '.json_encode($payload, JSON_THROW_ON_ERROR));
        requireCondition($response->headers->hasCacheControlDirective('no-store'), $path.' missing no-store');
        requireCondition($response->headers->get('Referrer-Policy') === 'no-referrer', $path.' missing no-referrer');
    } finally {
        $kernel->terminate($request, $response);
    }
}

try {
    $kernel->boot();
    $db = $kernel->getContainer()->get('doctrine')->getConnection();
    $receipts = (new ModuleMigrationRegistry())->read(dirname($root));
    foreach (['20261129103901', '20261129104001', '20261129112001', '20261130100001'] as $version) {
        requireCondition(isset($receipts['google-login/Version'.$version.'.php']), 'Missing native Google migration receipt '.$version);
    }
    requireCondition($db->createSchemaManager()->tablesExist(['symsvel_google_login_attempts', 'symsvel_google_login_identities', 'symsvel_settings', 'symsvel_users']), 'Missing migrated native tables');
    $settings = $db->fetchAllKeyValue("SELECT setting_key, value FROM symsvel_settings WHERE setting_key LIKE 'google-login.%'");
    requireCondition(count($settings) === 4 && ($settings['google-login.enabled'] ?? null) === '0', 'Native settings did not initialize Google disabled');
    requireCondition(array_key_exists('google-login.client_secret', $settings) && $settings['google-login.client_secret'] === null, 'A new installation must not have an OAuth secret');

    $trusted = 'https://app.qualification.test';
    $foreign = 'https://other.qualification.test';
    $proof = json_encode(['browser_proof' => str_repeat('a', 43)], JSON_THROW_ON_ERROR);
    checkResponse($kernel, '/apiopen/google-login/status', $trusted, '{}', 200, ['enabled' => false]);
    checkResponse($kernel, '/apiopen/google-login/status', $foreign, '{}', 403, ['error' => ['code' => 'forbidden']]);
    checkResponse($kernel, '/apiopen/google-login/start', $trusted, '{}', 400, ['error' => ['code' => 'invalid_request']]);
    checkResponse($kernel, '/apiopen/google-login/start', $trusted, $proof, 409, ['error' => ['code' => 'unavailable']]);
    checkResponse($kernel, '/apiopen/google-login/start', $foreign, $proof, 403, ['error' => ['code' => 'forbidden']]);
    foreach (['status', 'start', 'complete', 'unlink'] as $action) {
        checkResponse($kernel, '/api/google-login/profile/'.$action, $trusted, '{}', 401, ['error' => ['code' => 'unauthorized']]);
    }
    requireCondition((int) $db->fetchOne('SELECT COUNT(*) FROM symsvel_google_login_attempts') === 0, 'Rejected requests must not create attempts');
    requireCondition((int) $db->fetchOne('SELECT COUNT(*) FROM symsvel_google_login_identities') === 0, 'Rejected requests must not create identities');
} finally {
    $kernel->shutdown();
}

echo "Native migrated Back, persisted default Settings and nine HTTP rejection/default scenarios qualified.\n";
