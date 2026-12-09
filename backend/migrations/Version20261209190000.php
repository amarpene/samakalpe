<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Reset synthetic opening balances for Bridge accounts so balances derive from imported movements.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            'UPDATE accounts
             SET initial_balance_minor = 0
             WHERE id IN (SELECT account_id FROM bridge_accounts)',
        );
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Synthetic Bridge opening balances cannot be restored after recalculating account balances from transactions.');
    }
}
