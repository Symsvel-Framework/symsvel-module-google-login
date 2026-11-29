<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129103901 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $table = $schema->createTable('symsvel_google_login_attempts');
        foreach (['state_hash', 'proof_hash', 'configuration_hash', 'quota_hash'] as $key) {
            $table->addColumn($key, 'string', ['length' => 64]);
        }
        $table->addColumn('nonce', 'string', ['length' => 43, 'notnull' => false]);
        $table->addColumn('pkce_verifier', 'string', ['length' => 43, 'notnull' => false]);
        $table->addColumn('user_id', 'integer', ['notnull' => false]);
        $table->addColumn('mode', 'string', ['length' => 8]);
        $table->addColumn('expires_at', 'bigint');
        $table->addColumn('consumed_at', 'bigint', ['notnull' => false]);
        $table->setPrimaryKey(['state_hash']);
        $table->addUniqueIndex(['quota_hash'], 'uniq_google_login_quota');
        $table->addIndex(['expires_at'], 'idx_google_login_expiry');
        $table->addIndex(['user_id'], 'idx_google_login_user');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('symsvel_google_login_attempts');
    }
}
