<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129112001 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $schema->getTable('symsvel_google_login_attempts')->addColumn('grant_subject_hash', 'string', ['length' => 64, 'notnull' => false]);
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('symsvel_google_login_attempts')->dropColumn('grant_subject_hash');
    }
}
