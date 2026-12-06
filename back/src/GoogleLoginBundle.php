<?php

declare(strict_types=1);

namespace SymSvel\Module\GoogleLogin;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use SymSvel\Module\GoogleLogin\Authorization\GoogleAttemptStore;
use SymSvel\Module\GoogleLogin\Identity\GoogleIdentityStore;
use SymSvel\Module\GoogleLogin\Identity\GoogleExternalProvider;
use SymSvel\Module\GoogleLogin\Controller\GoogleLoginController;
use SymSvel\Module\GoogleLogin\Controller\GoogleProfileController;
use SymSvel\Module\GoogleLogin\Identity\GoogleProfile;
use SymSvel\Module\GoogleLogin\Identity\GoogleAccountResolver;
use SymSvel\Module\GoogleLogin\Identity\GoogleSecurityContributor;
use SymSvel\Module\GoogleLogin\Oidc\GoogleOidcClient;
use SymSvel\Module\GoogleLogin\Oidc\GoogleSignatureVerifier;
use SymSvel\Module\GoogleLogin\Oidc\LibraryGoogleSignatureVerifier;
use SymSvel\Module\GoogleLogin\Settings\GoogleLoginSettingProvider;
use SymSvel\Module\GoogleLogin\Settings\GoogleLoginSettings;

final class GoogleLoginBundle extends AbstractBundle
{
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->register(GoogleLoginSettingProvider::class)->addTag('symsvel.settings.definition_provider');
        $builder->register(GoogleLoginSettings::class)->setAutowired(true);
        $builder->register(GoogleAttemptStore::class)->setAutowired(true)
            ->setArgument('$db', new Reference('doctrine.dbal.default_connection'));
        $builder->register(LibraryGoogleSignatureVerifier::class)
            ->setArgument('$cache', new Reference('cache.app'));
        $builder->setAlias(GoogleSignatureVerifier::class, LibraryGoogleSignatureVerifier::class);
        $builder->register(GoogleOidcClient::class)->setAutowired(true);
        foreach ([GoogleIdentityStore::class, GoogleAccountResolver::class, GoogleSecurityContributor::class] as $service) {
            $builder->register($service)->setAutowired(true)
                ->setArgument('$db', new Reference('doctrine.dbal.default_connection'));
        }
        $builder->getDefinition(GoogleSecurityContributor::class)->addTag('symsvel.auth.app_principal_security_contributor');
        $builder->register(GoogleExternalProvider::class)->setAutowired(true)
            ->addTag('symsvel.auth.external_app_identity_provider');
        $builder->register(GoogleProfile::class)->setAutowired(true);
        $builder->register(GoogleProfileController::class)->setAutowired(true)->addTag('controller.service_arguments');
        $builder->register(GoogleLoginController::class)->setAutowired(true)->addTag('controller.service_arguments');
    }
}
