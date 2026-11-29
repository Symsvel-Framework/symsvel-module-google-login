<?php

declare(strict_types=1);

namespace SymSvel\Module\GoogleLogin\Settings;

use SymSvel\Module\Settings\Service\SettingDefinition;
use SymSvel\Module\Settings\Service\SettingDefinitionProviderInterface;

final class GoogleLoginSettingProvider implements SettingDefinitionProviderInterface
{
    public function definitions(): iterable
    {
        yield new SettingDefinition(key: 'enabled', label: 'Activer la connexion Google', group: 'google-login', type: 'boolean', required: true, defaultValue: '0');
        yield new SettingDefinition(key: 'client_id', label: 'Identifiant client OAuth Google', group: 'google-login');
        yield new SettingDefinition(key: 'client_secret', label: 'Secret client OAuth Google', group: 'google-login', secret: true);
        yield new SettingDefinition(key: 'registration_enabled', label: 'Autoriser les inscriptions Google', group: 'google-login', type: 'boolean', required: true, defaultValue: '1');
    }
}
