<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Restore Bridge banking connections and idempotent account and transaction synchronization.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE bridge_users (user_id UUID NOT NULL, bridge_user_uuid UUID NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(user_id))');
        $this->addSql('CREATE UNIQUE INDEX bridge_users_remote_unique ON bridge_users (bridge_user_uuid)');
        $this->addSql('ALTER TABLE bridge_users ADD CONSTRAINT bridge_users_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE TABLE bridge_accounts (user_id UUID NOT NULL, bridge_account_id BIGINT NOT NULL, bridge_item_id BIGINT NOT NULL, account_id UUID NOT NULL, PRIMARY KEY(user_id, bridge_account_id))');
        $this->addSql('CREATE UNIQUE INDEX bridge_accounts_local_unique ON bridge_accounts (account_id)');
        $this->addSql('ALTER TABLE bridge_accounts ADD CONSTRAINT bridge_accounts_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE bridge_accounts ADD CONSTRAINT bridge_accounts_account_fk FOREIGN KEY (account_id) REFERENCES accounts (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE financial_transactions ADD bridge_transaction_id BIGINT DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX bridge_transaction_unique ON financial_transactions (user_id, bridge_transaction_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX bridge_transaction_unique');
        $this->addSql('ALTER TABLE financial_transactions DROP bridge_transaction_id');
        $this->addSql('DROP TABLE bridge_accounts');
        $this->addSql('DROP TABLE bridge_users');
    }
}
