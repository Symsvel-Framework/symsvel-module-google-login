<?php

declare(strict_types=1);

namespace SymSvel\Module\GoogleLogin\Identity;

use Doctrine\DBAL\Connection;
use SymSvel\Module\Auth\Token\AppPrincipalSecurityContributor;

/** Erasure during the existing Users/Auth owner transaction, including anonymization. */
final readonly class GoogleSecurityContributor implements AppPrincipalSecurityContributor
{
    public function __construct(private Connection $db) {}

    public function moduleId(): string { return 'google-login'; }

    public function eraseAppPrincipal(int $userId): void
    {
        if ($userId < 1 || !$this->db->isTransactionActive()) {
            throw new \LogicException('Google identity erasure requires the owner transaction.');
        }
        $this->db->delete('symsvel_google_login_attempts', ['user_id' => $userId]);
        $this->db->delete('symsvel_google_login_identities', ['user_id' => $userId]);
    }
}
