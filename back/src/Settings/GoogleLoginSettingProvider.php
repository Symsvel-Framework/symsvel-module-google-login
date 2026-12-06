<?php

declare(strict_types=1);

namespace SymSvel\Module\GoogleLogin\Settings;

use SymSvel\Module\Settings\Service\SettingDefinition;
use SymSvel\Module\Settings\Service\SettingDefinitionProviderInterface;

final class GoogleLoginSettingProvider implements SettingDefinitionProviderInterface
{
    public function definitions(): iterable
    {
        yield new SettingDefinition(key: 'enabled', label: 'Enable Google sign-in', group: 'google-login', type: 'boolean', required: true, defaultValue: '0');
        yield new SettingDefinition(key: 'client_id', label: 'Google OAuth client ID', group: 'google-login');
        yield new SettingDefinition(key: 'client_secret', label: 'Google OAuth client secret', group: 'google-login', secret: true);
        yield new SettingDefinition(key: 'registration_enabled', label: 'Allow Google registration', group: 'google-login', type: 'boolean', required: true, defaultValue: '1');
    }
}
