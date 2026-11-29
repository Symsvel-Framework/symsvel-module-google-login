<?php

declare(strict_types=1);

namespace SymSvel\Module\GoogleLogin\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SymSvel\Module\GoogleLogin\Settings\GoogleLoginConfiguration;
use SymSvel\Module\GoogleLogin\Settings\GoogleLoginSettingProvider;

final class GoogleLoginConfigurationTest extends TestCase
{
    public function testSettingsDefaultOffAndSecretNeverPublic(): void
    {
        $definitions = iterator_to_array((new GoogleLoginSettingProvider())->definitions());
        self::assertSame('0', $definitions[0]->defaultValue);
        self::assertTrue($definitions[2]->secret);
        self::assertFalse($definitions[2]->public);
        self::assertFalse($definitions[2]->blocking);
        self::assertSame('1', $definitions[3]->defaultValue);
        self::assertNull(GoogleLoginConfiguration::fromSettings([], 'https://app.example.test', 'prod', str_repeat('a', 64)));
    }

    public function testOriginAndConfigurationFingerprint(): void
    {
        $values = ['google-login.enabled' => '1', 'google-login.client_id' => '123-abc.apps.googleusercontent.com', 'google-login.client_secret' => 'secret', 'google-login.registration_enabled' => '1'];
        $configuration = GoogleLoginConfiguration::fromSettings($values, 'https://app.example.test', 'prod', str_repeat('a', 64));
        self::assertNotNull($configuration);
        self::assertSame('https://app.example.test/google-login/callback', $configuration->redirectUri);
        self::assertTrue($configuration->registrationEnabled);
        self::assertNull(GoogleLoginConfiguration::fromSettings($values, 'https://app.example.test', 'prod', 'invalid'));
        self::assertNotSame($configuration->fingerprint(), GoogleLoginConfiguration::fromSettings($values, 'https://app.example.test', 'prod', str_repeat('b', 64))?->fingerprint());
        self::assertNotSame($configuration->fingerprint(), GoogleLoginConfiguration::fromSettings(array_replace($values, ['google-login.client_secret' => 'changed']), 'https://app.example.test', 'prod', str_repeat('a', 64))?->fingerprint());
        self::assertNotSame($configuration->fingerprint(), GoogleLoginConfiguration::fromSettings(array_replace($values, ['google-login.registration_enabled' => '0']), 'https://app.example.test', 'prod', str_repeat('a', 64))?->fingerprint());
        foreach (['https://app.example.test/other', 'https://bad@domain.test', 'http://localhost:8080', 'http://app.xt.local'] as $origin) {
            self::assertNull(GoogleLoginConfiguration::fromSettings($values, $origin, 'prod', str_repeat('a', 64)));
        }
        self::assertNotNull(GoogleLoginConfiguration::fromSettings($values, 'http://localhost:8080', 'dev', str_repeat('a', 64)));
        self::assertNull(GoogleLoginConfiguration::fromSettings($values, 'http://app.xt.local', 'dev', str_repeat('a', 64)));
        self::assertNull(GoogleLoginConfiguration::fromSettings(array_replace($values, ['google-login.enabled' => '0']), 'https://app.example.test', 'prod', str_repeat('a', 64)));
    }
}
