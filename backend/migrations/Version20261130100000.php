<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Replace the previous banking integration with Bridge.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP INDEX IF EXISTS powens_transaction_unique');
        $this->addSql('ALTER TABLE financial_transactions DROP COLUMN IF EXISTS powens_transaction_id');
        $this->addSql('DROP TABLE IF EXISTS powens_accounts');
        $this->addSql('DROP TABLE IF EXISTS powens_ignored_accounts');
        $this->addSql('DROP TABLE IF EXISTS powens_connect_states');
        $this->addSql('DROP TABLE IF EXISTS powens_connections');
        $this->addSql('DROP TABLE IF EXISTS powens_users');

        $this->addSql('CREATE TABLE bridge_users (user_id UUID NOT NULL, bridge_user_uuid UUID NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(user_id))');
        $this->addSql('CREATE UNIQUE INDEX bridge_users_remote_unique ON bridge_users (bridge_user_uuid)');
        $this->addSql('ALTER TABLE bridge_users ADD CONSTRAINT bridge_users_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE TABLE bridge_items (user_id UUID NOT NULL, bridge_item_id BIGINT NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(user_id, bridge_item_id))');
        $this->addSql('ALTER TABLE bridge_items ADD CONSTRAINT bridge_items_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE TABLE bridge_accounts (user_id UUID NOT NULL, bridge_account_id BIGINT NOT NULL, bridge_item_id BIGINT NOT NULL, account_id UUID NOT NULL, PRIMARY KEY(user_id, bridge_account_id))');
        $this->addSql('CREATE UNIQUE INDEX bridge_accounts_local_unique ON bridge_accounts (account_id)');
        $this->addSql('ALTER TABLE bridge_accounts ADD CONSTRAINT bridge_accounts_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE bridge_accounts ADD CONSTRAINT bridge_accounts_account_fk FOREIGN KEY (account_id) REFERENCES accounts (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE TABLE bridge_ignored_accounts (user_id UUID NOT NULL, bridge_account_id BIGINT NOT NULL, ignored_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(user_id, bridge_account_id))');
        $this->addSql('ALTER TABLE bridge_ignored_accounts ADD CONSTRAINT bridge_ignored_accounts_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE financial_transactions ADD bridge_transaction_id BIGINT DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX bridge_transaction_unique ON financial_transactions (user_id, bridge_transaction_id)');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Imported account and transaction mappings cannot be restored after removing the previous schema.');
    }
}
