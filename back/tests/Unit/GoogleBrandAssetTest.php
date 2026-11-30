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
}
