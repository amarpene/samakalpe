<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209203000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store Bridge categories and preserve manually selected transaction categories during synchronization.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE categories ADD bridge_category_id BIGINT DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX bridge_category_unique ON categories (user_id, bridge_category_id) WHERE bridge_category_id IS NOT NULL');
        $this->addSql('ALTER TABLE financial_transactions ADD bridge_category_id BIGINT DEFAULT NULL, ADD category_is_manual BOOLEAN NOT NULL DEFAULT FALSE');
        $this->addSql('UPDATE financial_transactions SET category_is_manual = TRUE WHERE bridge_transaction_id IS NOT NULL AND category_id IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE financial_transactions DROP bridge_category_id, DROP category_is_manual');
        $this->addSql('DROP INDEX bridge_category_unique');
        $this->addSql('ALTER TABLE categories DROP bridge_category_id');
    }
}
