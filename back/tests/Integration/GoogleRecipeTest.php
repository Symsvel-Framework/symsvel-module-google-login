<?php

declare(strict_types=1);

namespace SymSvel\Module\GoogleLogin\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Attribute\Route;
use SymSvel\Module\GoogleLogin\GoogleLoginBundle;
use SymSvel\Tooling\Module\ComposerModuleRouteSynchronizer;

/** The unpublished Flex template and local Composer import must agree. */
final class GoogleRecipeTest extends TestCase
{
    public function testRecipeAndNativeLocalImportExposeExactlyTheExpectedRoutes(): void
    {
        $source = dirname(__DIR__, 3);
        $recipe = json_decode((string) file_get_contents($source.'/recipe/recipe.json'), true, 32, JSON_THROW_ON_ERROR);
        $package = $recipe['manifests']['symsvel-framework/module-google-login'];
        self::assertSame(['all'], $package['manifest']['bundles'][GoogleLoginBundle::class]);
        self::assertSame(['config/' => '%CONFIG_DIR%/'], $package['manifest']['copy-from-recipe']);
        self::assertSame('REPLACE_WITH_RECIPE_COMMIT_SHA', $package['ref']);
        $file = $package['files']['config/routes/google-login.yaml'];
        self::assertFalse($file['executable']);
        $relative = '../../vendor/symsvel-framework/module-google-login/back/src/Controller/';
        self::assertSame([
            'google-login:', '    resource:', "        path: '".$relative."'",
            '        namespace: SymSvel\Module\GoogleLogin\Controller', '    type: attribute', '',
        ], $file['contents']);
        $workspace = sys_get_temp_dir().'/symsvel-google-recipe-'.bin2hex(random_bytes(8));
        $backend = $workspace.'/backend';
        mkdir($backend.'/vendor/composer', 0700, true);
        mkdir($backend.'/vendor/symsvel-framework', 0700, true);
        mkdir($backend.'/config/routes', 0700, true);
        $entry = $backend.'/vendor/symsvel-framework/module-google-login';
        $metadata = $backend.'/vendor/composer/installed.json';
        $import = $backend.'/config/routes/google-login.yaml';
        try {
            self::assertTrue(symlink($source, $entry));
            file_put_contents($metadata, json_encode(['packages' => [[
                'name' => 'symsvel-framework/module-google-login',
                'install-path' => '../symsvel-framework/module-google-login',
            ]]], JSON_THROW_ON_ERROR));
            $sync = new ComposerModuleRouteSynchronizer();
            self::assertSame(['written' => 1, 'removed' => 0, 'external' => 0], $sync->sync($backend));
            $generated = explode("\n", (string) file_get_contents($import));
            array_shift($generated); // Tooling ownership comment is not part of Flex.
            self::assertSame($file['contents'], $generated);
            $controllers = realpath(dirname($import).'/'.$relative);
            self::assertSame(realpath($source.'/back/src/Controller'), $controllers);

            $actual = [];
            foreach (glob($controllers.'/*.php') ?: [] as $path) {
                $class = new \ReflectionClass('SymSvel\Module\GoogleLogin\Controller\\'.basename($path, '.php'));
                foreach ($class->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                    foreach ($method->getAttributes(Route::class) as $attribute) {
                        $route = $attribute->newInstance();
                        self::assertSame(['POST'], $route->getMethods());
                        self::assertArrayNotHasKey($route->getName(), $actual);
                        $actual[$route->getName()] = $route->getPath();
                    }
                }
            }
            ksort($actual);
            self::assertSame([
                'symsvel_google_login_start' => '/apiopen/google-login/start',
                'symsvel_google_login_status' => '/apiopen/google-login/status',
                'symsvel_google_profile_complete' => '/api/google-login/profile/complete',
                'symsvel_google_profile_start' => '/api/google-login/profile/start',
                'symsvel_google_profile_status' => '/api/google-login/profile/status',
                'symsvel_google_profile_unlink' => '/api/google-login/profile/unlink',
            ], $actual);

            self::assertSame(['written' => 0, 'removed' => 0, 'external' => 0], $sync->sync($backend));
            unlink($entry);
            file_put_contents($metadata, '{"packages":[]}');
            self::assertSame(['written' => 0, 'removed' => 1, 'external' => 0], $sync->sync($backend));
            self::assertFileDoesNotExist($import);
        } finally {
            // Do not follow the package symlink into the repository.
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($workspace, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($iterator as $item) {
                if ($item->isLink() || $item->isFile()) unlink($item->getPathname());
                else rmdir($item->getPathname());
            }
            rmdir($workspace);
        }
    }
}
