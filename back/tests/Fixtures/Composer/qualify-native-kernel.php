<?php

declare(strict_types=1);

// Disposable installed Back fixture. No Flex catalog writes or real database.
$root = realpath($argv[1] ?? '');
if ($root === false || !is_file($root.'/vendor/autoload.php') ||
    !is_link($root.'/vendor/symsvel-framework/module-google-login') ||
    realpath($root.'/vendor/symsvel-framework/module-google-login') !== realpath(dirname(__DIR__, 4))) {
    throw new RuntimeException('An isolated installed Back qualification directory is required.');
}
require $root.'/vendor/autoload.php';

$googleBundle = \SymSvel\Module\GoogleLogin\GoogleLoginBundle::class;
$nativeMap = require $root.'/.symsvel/bundles.php';
$bundlesPath = $root.'/config/bundles.php';
$bundles = require $bundlesPath;
if (!in_array($googleBundle, $nativeMap, true)) {
    throw new RuntimeException('Google bundle missing from the native Tooling bundle map.');
}
// Flex is deliberately disabled: register the exact bundle map emitted by
// Back precache in the temporary fixture, not in any tracked Back config.
foreach ($nativeMap as $bundle) {
    $bundles[$bundle] = ['all' => true];
}
file_put_contents($bundlesPath, "<?php\n\nreturn ".var_export($bundles, true).";\n");

$import = $root.'/config/routes/google-login.yaml';
if (!is_file($import) || !str_contains((string) file_get_contents($import), '../../vendor/symsvel-framework/module-google-login/back/src/Controller/')) {
    throw new RuntimeException('Google route import missing after native precache.');
}
$_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'test';
$_SERVER['APP_DEBUG'] = $_ENV['APP_DEBUG'] = '0';
$_SERVER['APP_SECRET'] = $_ENV['APP_SECRET'] = 'qualification-only-not-a-production-secret';
(new \Symfony\Component\Dotenv\Dotenv())->bootEnv($root.'/.env');
$kernel = new \App\Kernel('test', false);
try {
    $kernel->boot();
    $app = new \Symfony\Bundle\FrameworkBundle\Console\Application($kernel);
    $app->setAutoExit(false);
    $output = new \Symfony\Component\Console\Output\BufferedOutput();
    $input = new \Symfony\Component\Console\Input\ArrayInput(['command' => 'lint:container', '--no-interaction' => true]);
    $exit = $app->run($input, $output);
    echo $output->fetch();
    if ($exit !== 0) {
        throw new RuntimeException('Installed Back container failed lint.');
    }

    $routes = $kernel->getContainer()->get('router')->getRouteCollection();
    $expected = [
        'symsvel_google_login_start' => '/apiopen/google-login/start',
        'symsvel_google_login_status' => '/apiopen/google-login/status',
        'symsvel_google_profile_complete' => '/api/google-login/profile/complete',
        'symsvel_google_profile_start' => '/api/google-login/profile/start',
        'symsvel_google_profile_status' => '/api/google-login/profile/status',
        'symsvel_google_profile_unlink' => '/api/google-login/profile/unlink',
    ];
    $actual = [];
    foreach ($routes->all() as $name => $route) {
        if (!str_starts_with($name, 'symsvel_google_')) {
            continue;
        }
        if ($route->getMethods() !== ['POST']) {
            throw new RuntimeException('Unexpected HTTP methods on '.$name);
        }
        $actual[$name] = $route->getPath();
    }
    ksort($actual);
    if ($actual !== $expected) {
        throw new RuntimeException('Unexpected installed Google routes: '.json_encode($actual, JSON_THROW_ON_ERROR));
    }
    echo "Installed Back container and six Google POST routes qualified.\n";
} finally {
    $kernel->shutdown();
}
