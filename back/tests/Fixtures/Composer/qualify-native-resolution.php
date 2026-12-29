<?php

declare(strict_types=1);

// Extend the real Back native solver fixture in a disposable workspace.
// Never change a project's Composer manifest, install vendors or run Flex.
$source = realpath(dirname(__DIR__, 4));
$target = realpath($argv[1] ?? '');
$mode = $argv[2] ?? '';
$head = $argv[3] ?? '';
if ($source === false || $target === false || $source === $target ||
    !is_dir($target) || !in_array($mode, ['--prepare', '--verify'], true) ||
    !preg_match('/^[a-f0-9]{40}$/D', $head)) {
    throw new RuntimeException('A separate native fixture directory and Google Login HEAD are required.');
}

$pins = [
    'module-documents' => ['dev-dev', '7f8bf91bf8411a60dc1fa656af266868aefd2e85'],
    'module-mails' => ['dev-dev', 'fb52679c4ebddce06001eae4c80cebd28af76e41'],
    'module-auth' => ['dev-dev', '1a7da018e4834f587a13f7b4afc0157b0a2b8dc3'],
    'module-settings' => ['dev-dev', 'f157a6227cbe0da942124cd087d20da57e2a0988'],
    'module-two-factor' => ['dev-dev', '2f4bcaac0179262a1417ef03dd2b9e39928affce'],
    'module-users' => ['dev-dev', '544a3058f7fcb680346267b260ad469207978d88'],
    'module-gdpr' => ['dev-dev', '4b3a803f23f8a8b397284b9d79e71564b4f89f9f'],
    'module-tracking' => ['dev-dev', '9ab92ec03844c56e1ed37bfa9d68d926a40552bb'],
    'tooling' => ['dev-dev', '47982a56dd2b2490621876a6f0d8d7085f74377d'],
];
$manifest = json_decode((string) file_get_contents($target.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
$google = 'symsvel-framework/module-google-login';
if (($manifest['name'] ?? null) !== 'symsvel-framework/back' ||
    ($manifest['require']['symsvel-framework/module-users'] ?? null) === null) {
    throw new RuntimeException('The Back native all-components fixture is required.');
}
if ($mode === '--prepare') {
    if (is_file($target.'/composer.lock') || is_dir($target.'/vendor') ||
        isset($manifest['require'][$google])) {
        throw new RuntimeException('The native resolution fixture must be fresh.');
    }
    foreach ($pins as $slug => [$branch, $sha]) {
        $package = 'symsvel-framework/'.$slug;
        $constraint = $branch; // Normal dev graph; verify the integrated revision in the lock.
        if ($slug === 'tooling') {
            $manifest['require-dev'][$package] = $constraint;
        } else {
            $manifest['require'][$package] = $constraint;
        }
    }
    $manifest['require'][$google] = 'dev-dev';
    // Allow only Symfony Runtime to generate its real autoload_runtime.php.
    // Flex and all other Composer plugins remain disabled in this fixture.
    $manifest['config']['allow-plugins'] = ['symfony/runtime' => true, '*' => false];
    array_unshift($manifest['repositories'], [
        'type' => 'path',
        'url' => $source,
        'options' => ['symlink' => true, 'versions' => [$google => 'dev-dev']],
    ]);
    $manifest['repositories'][] = [
        'type' => 'vcs',
        'url' => 'https://github.com/Symsvel-Framework/symsvel-module-tracking.git',
    ];
    // Predeclare the exact official dev fallback expected by Tooling.
    // Adding it later via composer config would prepend it before our path.
    $manifest['repositories']['module-google-login-dev'] = [
        'type' => 'vcs',
        'url' => 'https://github.com/Symsvel-Framework/symsvel-module-google-login.git',
    ];
    file_put_contents($target.'/composer.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
    exit(0);
}

$lock = json_decode((string) file_get_contents($target.'/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
$packages = array_column(array_merge($lock['packages'], $lock['packages-dev']), null, 'name');
foreach ($pins as $slug => [$branch, $sha]) {
    $package = 'symsvel-framework/'.$slug;
    $resolved = $packages[$package] ?? [];
    if (($resolved['version'] ?? null) !== $branch || ($resolved['source']['reference'] ?? null) !== $sha) {
        throw new RuntimeException($package.' did not resolve to the qualified revision.');
    }
    echo $package.' '.$branch.' '.$sha."\n";
}
foreach (array_merge($manifest['require'], $manifest['require-dev']) as $package => $constraint) {
    if (!str_starts_with($package, 'symsvel-framework/') || $constraint !== 'dev-dev') {
        continue;
    }
    if (($packages[$package]['version'] ?? null) !== 'dev-dev') {
        throw new RuntimeException($package.' did not resolve to dev-dev.');
    }
}
$resolved = $packages[$google]['dist'] ?? [];
if (($resolved['type'] ?? null) !== 'path' ||
    realpath($resolved['url'] ?? '') !== $source ||
    ($resolved['reference'] ?? null) !== $head) {
    throw new RuntimeException('Google Login did not resolve to the exact checked-out source.');
}
echo $google.' dev-dev '.$head."\n";
