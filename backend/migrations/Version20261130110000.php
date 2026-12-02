<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remove password reset and email notification data.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS notification_deliveries');
        $this->addSql('DROP TABLE IF EXISTS password_reset_tokens');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Password reset and notification delivery data cannot be restored.');
    }
}
