<?php

declare(strict_types=1);

namespace SymSvel\Module\GoogleLogin\Settings;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use SymSvel\Module\Settings\Service\SettingManager;

final readonly class GoogleLoginSettings
{
    private const KEYS = ['google-login.enabled', 'google-login.client_id', 'google-login.client_secret', 'google-login.registration_enabled'];

    public function __construct(
        private SettingManager $settings,
        #[Autowire('%kernel.environment%')] private string $environment,
        private ?string $explicitAppOrigin = null,
    ) {}

    public function current(bool $lock = false): ?GoogleLoginConfiguration
    {
        $origin = $this->explicitAppOrigin ?? ($_SERVER['SYMSVEL_APP_ORIGIN'] ?? $_ENV['SYMSVEL_APP_ORIGIN'] ?? getenv('SYMSVEL_APP_ORIGIN'));
        if (!is_string($origin)) return null;
        return GoogleLoginConfiguration::fromSettings($this->settings->currentValues(self::KEYS, $lock), $origin, $this->environment);
    }
}
