<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remove recurring transaction schedules while preserving generated financial transactions.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE financial_transactions DROP CONSTRAINT transactions_recurring_fk');
        $this->addSql('DROP INDEX recurring_occurrence_unique');
        $this->addSql('ALTER TABLE financial_transactions DROP COLUMN recurring_transaction_id, DROP COLUMN recurrence_occurrence');
        $this->addSql('DROP TABLE recurring_transactions');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE financial_transactions ADD recurring_transaction_id UUID DEFAULT NULL, ADD recurrence_occurrence DATE DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX recurring_occurrence_unique ON financial_transactions (recurring_transaction_id, recurrence_occurrence) WHERE recurring_transaction_id IS NOT NULL');

        $this->addSql('CREATE TABLE recurring_transactions (id UUID NOT NULL, user_id UUID NOT NULL, account_id UUID NOT NULL, category_id UUID DEFAULT NULL, label VARCHAR(180) NOT NULL, amount_minor BIGINT NOT NULL, type VARCHAR(20) NOT NULL, frequency VARCHAR(20) NOT NULL, start_date DATE NOT NULL, end_date DATE DEFAULT NULL, next_occurrence DATE NOT NULL, payment_method VARCHAR(30) NOT NULL DEFAULT \'CARD\', is_active BOOLEAN NOT NULL DEFAULT TRUE, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(id), CONSTRAINT recurring_amount_positive CHECK (amount_minor > 0), CONSTRAINT recurring_type_valid CHECK (type IN (\'INCOME\', \'EXPENSE\')), CONSTRAINT recurring_frequency_valid CHECK (frequency IN (\'DAILY\', \'WEEKLY\', \'MONTHLY\', \'QUARTERLY\', \'YEARLY\')))');
        $this->addSql('CREATE INDEX recurring_due_idx ON recurring_transactions (is_active, next_occurrence)');
        $this->addSql('ALTER TABLE recurring_transactions ADD CONSTRAINT recurring_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE recurring_transactions ADD CONSTRAINT recurring_account_fk FOREIGN KEY (account_id) REFERENCES accounts (id) ON DELETE RESTRICT NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE recurring_transactions ADD CONSTRAINT recurring_category_fk FOREIGN KEY (category_id) REFERENCES categories (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE financial_transactions ADD CONSTRAINT transactions_recurring_fk FOREIGN KEY (recurring_transaction_id) REFERENCES recurring_transactions (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE');
    }
}
