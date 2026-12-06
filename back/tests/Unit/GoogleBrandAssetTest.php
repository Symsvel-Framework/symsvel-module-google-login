<?php

declare(strict_types=1);

namespace SymSvel\Module\GoogleLogin\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class GoogleBrandAssetTest extends TestCase
{
    public function testOfficialMarkPixelsArePreserved(): void
    {
        $path = dirname(__DIR__, 3).'/app/src/lib/modules/google-login/google-mark.png';
        self::assertSame('03b35a930aaec693c681f69e343e58b3293aff47299c9f32c72aef3e3eede5bb', hash_file('sha256', $path));
        $size = getimagesize($path);
        self::assertIsArray($size);
        self::assertSame(40, $size[0]);
        self::assertSame(40, $size[1]);
        self::assertSame('image/png', $size['mime']);
    }

    public function testGoogleSansAndLicenseMatchUpstreamBlobs(): void
    {
        $root = dirname(__DIR__, 3).'/app/src/lib/modules/google-login/';
        $font = file_get_contents($root.'google-sans-latin-500-normal.woff2');
        self::assertIsString($font);
        self::assertSame('wOF2', substr($font, 0, 4));
        self::assertSame('135f4c331aea823d2cd14e055d76c749b3f4965e', sha1('blob '.strlen($font)."\0".$font));
        $license = file_get_contents($root.'google-sans-OFL.txt');
        self::assertIsString($license);
        self::assertSame('46a57b05fbb77156d391dd87f29d95540f3880a1', sha1('blob '.strlen($license)."\0".$license));
        self::assertStringContainsString('SIL OPEN FONT LICENSE Version 1.1', $license);
    }
}
