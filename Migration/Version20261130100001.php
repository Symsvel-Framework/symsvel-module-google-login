<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Removal guard, executed before the older destructive down migrations. */
final class Version20261130100001 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // No schema change. Keep previous migration sources immutable.
    }

    public function down(Schema $schema): void
    {
        // A hash cannot tell whether its owner knows a usable local password.
        // Require explicit native profile unlink (or legitimate account erasure)
        // rather than silently dropping even one association.
        $this->abortIf(
            (int) $this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_google_login_identities') !== 0,
            'Google Login removal blocked: unlink all Google accounts using the native profile before removing this module.',
        );
        $enabled = $this->connection->fetchOne('SELECT value FROM symsvel_settings WHERE setting_key = ?', ['google-login.enabled']);
        // A missing row is expected during rollback of an initial installation
        // before Settings synchronization. Any other non-disabled value is unsafe.
        $this->abortIf(
            $enabled !== false && $enabled !== '0',
            'Google Login removal blocked: disable Google Login in Settings before removal.',
        );
    }
}
