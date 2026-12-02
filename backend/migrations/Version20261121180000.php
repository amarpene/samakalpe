<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261121180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add Powens bank connection, account mapping and transaction import support.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE powens_users (user_id UUID NOT NULL, powens_user_id BIGINT NOT NULL, token_cipher TEXT NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(user_id))');
        $this->addSql('CREATE UNIQUE INDEX powens_users_remote_unique ON powens_users (powens_user_id)');
        $this->addSql('ALTER TABLE powens_users ADD CONSTRAINT powens_users_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE TABLE powens_connections (user_id UUID NOT NULL, powens_connection_id BIGINT NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(user_id, powens_connection_id))');
        $this->addSql('ALTER TABLE powens_connections ADD CONSTRAINT powens_connections_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE TABLE powens_connect_states (state_hash CHAR(64) NOT NULL, user_id UUID NOT NULL, expires_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY(state_hash))');
        $this->addSql('CREATE INDEX powens_connect_states_expiry_idx ON powens_connect_states (expires_at)');
        $this->addSql('ALTER TABLE powens_connect_states ADD CONSTRAINT powens_connect_states_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE TABLE powens_accounts (user_id UUID NOT NULL, powens_account_id BIGINT NOT NULL, powens_connection_id BIGINT NOT NULL, account_id UUID NOT NULL, PRIMARY KEY(user_id, powens_account_id))');
        $this->addSql('CREATE UNIQUE INDEX powens_accounts_local_unique ON powens_accounts (account_id)');
        $this->addSql('ALTER TABLE powens_accounts ADD CONSTRAINT powens_accounts_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE powens_accounts ADD CONSTRAINT powens_accounts_account_fk FOREIGN KEY (account_id) REFERENCES accounts (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE financial_transactions ADD powens_transaction_id BIGINT DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX powens_transaction_unique ON financial_transactions (user_id, powens_transaction_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX powens_transaction_unique');
        $this->addSql('ALTER TABLE financial_transactions DROP powens_transaction_id');
        $this->addSql('DROP TABLE powens_accounts');
        $this->addSql('DROP TABLE powens_connect_states');
        $this->addSql('DROP TABLE powens_connections');
        $this->addSql('DROP TABLE powens_users');
    }
}
