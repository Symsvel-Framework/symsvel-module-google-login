<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129104001 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $table = $schema->createTable('symsvel_google_login_identities');
        $table->addColumn('subject_hash', 'string', ['length' => 64]);
        $table->addColumn('user_id', 'integer');
        $table->addColumn('linked_at', 'bigint');
        $table->setPrimaryKey(['subject_hash']);
        $table->addUniqueIndex(['user_id'], 'uniq_google_login_user');
        $table->addForeignKeyConstraint('symsvel_users', ['user_id'], ['id'], ['onDelete' => 'CASCADE'], 'fk_google_login_identity_user');
        $schema->getTable('symsvel_google_login_attempts')
            ->addForeignKeyConstraint('symsvel_users', ['user_id'], ['id'], ['onDelete' => 'CASCADE'], 'fk_google_login_attempt_user');
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('symsvel_google_login_attempts')->removeForeignKey('fk_google_login_attempt_user');
        $schema->dropTable('symsvel_google_login_identities');
    }
}
