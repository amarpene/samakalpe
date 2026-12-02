<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261105210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create Finora users, accounts, transactions, categories, budgets and savings goals.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE users (id UUID NOT NULL, email VARCHAR(180) NOT NULL, roles JSON NOT NULL, password VARCHAR(255) NOT NULL, first_name VARCHAR(80) NOT NULL, last_name VARCHAR(80) NOT NULL, currency VARCHAR(3) NOT NULL, locale VARCHAR(5) NOT NULL, timezone VARCHAR(40) NOT NULL, PRIMARY KEY(id))');
        $this->addSql('CREATE UNIQUE INDEX users_email_unique ON users (email)');
        $this->addSql('CREATE TABLE accounts (id UUID NOT NULL, user_id UUID NOT NULL, name VARCHAR(100) NOT NULL, type VARCHAR(20) NOT NULL, bank_name VARCHAR(100) DEFAULT NULL, initial_balance_minor BIGINT NOT NULL DEFAULT 0, currency VARCHAR(3) NOT NULL DEFAULT \'EUR\', color VARCHAR(7) NOT NULL DEFAULT \'#2479E8\', created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP, archived_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY(id))');
        $this->addSql('CREATE INDEX accounts_user_idx ON accounts (user_id)');
        $this->addSql('ALTER TABLE accounts ADD CONSTRAINT accounts_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE TABLE categories (id UUID NOT NULL, user_id UUID DEFAULT NULL, parent_id UUID DEFAULT NULL, name VARCHAR(100) NOT NULL, type VARCHAR(20) NOT NULL, color VARCHAR(7) NOT NULL DEFAULT \'#94A3B8\', icon VARCHAR(50) NOT NULL DEFAULT \'tag\', is_system BOOLEAN NOT NULL DEFAULT FALSE, is_active BOOLEAN NOT NULL DEFAULT TRUE, PRIMARY KEY(id))');
        $this->addSql('CREATE INDEX categories_owner_idx ON categories (user_id)');
        $this->addSql('ALTER TABLE categories ADD CONSTRAINT categories_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE categories ADD CONSTRAINT categories_parent_fk FOREIGN KEY (parent_id) REFERENCES categories (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE TABLE themes (id UUID NOT NULL, user_id UUID NOT NULL, name VARCHAR(100) NOT NULL, description TEXT DEFAULT NULL, color VARCHAR(7) NOT NULL DEFAULT \'#6B67E8\', icon VARCHAR(50) NOT NULL DEFAULT \'sparkles\', is_active BOOLEAN NOT NULL DEFAULT TRUE, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(id))');
        $this->addSql('ALTER TABLE themes ADD CONSTRAINT themes_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE TABLE financial_transactions (id UUID NOT NULL, user_id UUID NOT NULL, account_id UUID NOT NULL, transfer_account_id UUID DEFAULT NULL, category_id UUID DEFAULT NULL, type VARCHAR(20) NOT NULL, label VARCHAR(180) NOT NULL, amount_minor BIGINT NOT NULL, currency VARCHAR(3) NOT NULL DEFAULT \'EUR\', transaction_date DATE NOT NULL, description TEXT DEFAULT NULL, payment_method VARCHAR(30) NOT NULL DEFAULT \'CARD\', created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP, deleted_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY(id), CONSTRAINT positive_transaction_amount CHECK (amount_minor > 0), CONSTRAINT valid_transaction_type CHECK (type IN (\'INCOME\', \'EXPENSE\', \'TRANSFER\')), CONSTRAINT valid_transfer_accounts CHECK (type <> \'TRANSFER\' OR (transfer_account_id IS NOT NULL AND transfer_account_id <> account_id)))');
        $this->addSql('CREATE INDEX transactions_owner_date_idx ON financial_transactions (user_id, transaction_date DESC)');
        $this->addSql('CREATE INDEX transactions_account_idx ON financial_transactions (account_id)');
        $this->addSql('ALTER TABLE financial_transactions ADD CONSTRAINT transactions_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE financial_transactions ADD CONSTRAINT transactions_account_fk FOREIGN KEY (account_id) REFERENCES accounts (id) ON DELETE RESTRICT NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE financial_transactions ADD CONSTRAINT transactions_transfer_account_fk FOREIGN KEY (transfer_account_id) REFERENCES accounts (id) ON DELETE RESTRICT NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE financial_transactions ADD CONSTRAINT transactions_category_fk FOREIGN KEY (category_id) REFERENCES categories (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE TABLE transaction_themes (transaction_id UUID NOT NULL, theme_id UUID NOT NULL, allocation_weight NUMERIC(5,2) DEFAULT NULL, PRIMARY KEY(transaction_id, theme_id))');
        $this->addSql('ALTER TABLE transaction_themes ADD CONSTRAINT transaction_themes_transaction_fk FOREIGN KEY (transaction_id) REFERENCES financial_transactions (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE transaction_themes ADD CONSTRAINT transaction_themes_theme_fk FOREIGN KEY (theme_id) REFERENCES themes (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE TABLE budgets (id UUID NOT NULL, user_id UUID NOT NULL, category_id UUID DEFAULT NULL, theme_id UUID DEFAULT NULL, name VARCHAR(100) NOT NULL, amount_minor BIGINT NOT NULL, currency VARCHAR(3) NOT NULL DEFAULT \'EUR\', start_date DATE NOT NULL, end_date DATE NOT NULL, alert_threshold SMALLINT NOT NULL DEFAULT 80, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(id), CONSTRAINT positive_budget_amount CHECK (amount_minor > 0))');
        $this->addSql('CREATE INDEX budgets_owner_period_idx ON budgets (user_id, start_date, end_date)');
        $this->addSql('ALTER TABLE budgets ADD CONSTRAINT budgets_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE budgets ADD CONSTRAINT budgets_category_fk FOREIGN KEY (category_id) REFERENCES categories (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE budgets ADD CONSTRAINT budgets_theme_fk FOREIGN KEY (theme_id) REFERENCES themes (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE TABLE savings_goals (id UUID NOT NULL, user_id UUID NOT NULL, name VARCHAR(100) NOT NULL, description TEXT DEFAULT NULL, target_amount_minor BIGINT NOT NULL, saved_amount_minor BIGINT NOT NULL DEFAULT 0, currency VARCHAR(3) NOT NULL DEFAULT \'EUR\', target_date DATE DEFAULT NULL, color VARCHAR(7) NOT NULL DEFAULT \'#6B67E8\', status VARCHAR(20) NOT NULL DEFAULT \'ACTIVE\', created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(id), CONSTRAINT positive_savings_target CHECK (target_amount_minor > 0))');
        $this->addSql('ALTER TABLE savings_goals ADD CONSTRAINT savings_goals_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE TABLE savings_goal_contributions (id UUID NOT NULL, savings_goal_id UUID NOT NULL, amount_minor BIGINT NOT NULL, contribution_date DATE NOT NULL, note VARCHAR(180) DEFAULT NULL, PRIMARY KEY(id), CONSTRAINT nonzero_contribution CHECK (amount_minor <> 0))');
        $this->addSql('ALTER TABLE savings_goal_contributions ADD CONSTRAINT savings_contributions_goal_fk FOREIGN KEY (savings_goal_id) REFERENCES savings_goals (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE savings_goal_contributions');
        $this->addSql('DROP TABLE savings_goals');
        $this->addSql('DROP TABLE budgets');
        $this->addSql('DROP TABLE transaction_themes');
        $this->addSql('DROP TABLE financial_transactions');
        $this->addSql('DROP TABLE themes');
        $this->addSql('DROP TABLE categories');
        $this->addSql('DROP TABLE accounts');
        $this->addSql('DROP TABLE users');
    }
}
