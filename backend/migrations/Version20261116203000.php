<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261116203000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Link savings goal movements to the account they debit or credit.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE savings_goal_contributions ADD account_id UUID DEFAULT NULL');
        $this->addSql('CREATE INDEX savings_contributions_account_idx ON savings_goal_contributions (account_id)');
        $this->addSql('ALTER TABLE savings_goal_contributions ADD CONSTRAINT savings_contributions_account_fk FOREIGN KEY (account_id) REFERENCES accounts (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE savings_goal_contributions DROP CONSTRAINT savings_contributions_account_fk');
        $this->addSql('DROP INDEX savings_contributions_account_idx');
        $this->addSql('ALTER TABLE savings_goal_contributions DROP account_id');
    }
}
