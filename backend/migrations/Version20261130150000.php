<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remove Bridge banking integration metadata while keeping imported accounts and transactions.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP INDEX bridge_transaction_unique');
        $this->addSql('ALTER TABLE financial_transactions DROP COLUMN bridge_transaction_id');
        $this->addSql('DROP TABLE bridge_accounts');
        $this->addSql('DROP TABLE bridge_ignored_accounts');
        $this->addSql('DROP TABLE bridge_items');
        $this->addSql('DROP TABLE bridge_users');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Bridge user and account mappings cannot be restored after removing the integration.');
    }
}
