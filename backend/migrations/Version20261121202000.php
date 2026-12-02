<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261121202000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remember Powens accounts explicitly deleted by users to prevent reimport.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE powens_ignored_accounts (user_id UUID NOT NULL, powens_account_id BIGINT NOT NULL, ignored_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(user_id, powens_account_id))');
        $this->addSql('ALTER TABLE powens_ignored_accounts ADD CONSTRAINT powens_ignored_accounts_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE powens_ignored_accounts');
    }
}
