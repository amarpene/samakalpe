<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261121200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Associate budgets with their selected account and keep legacy global budgets.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE budgets ADD account_id UUID DEFAULT NULL');
        $this->addSql('CREATE INDEX budgets_account_idx ON budgets (account_id)');
        $this->addSql('ALTER TABLE budgets ADD CONSTRAINT budgets_account_fk FOREIGN KEY (account_id) REFERENCES accounts (id) ON DELETE RESTRICT NOT DEFERRABLE INITIALLY IMMEDIATE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE budgets DROP CONSTRAINT budgets_account_fk');
        $this->addSql('DROP INDEX budgets_account_idx');
        $this->addSql('ALTER TABLE budgets DROP account_id');
    }
}
