<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261105220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store idempotency keys for email notification delivery.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE notification_deliveries (event_key VARCHAR(255) NOT NULL, user_id UUID NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(event_key))');
        $this->addSql('CREATE INDEX notification_deliveries_user_idx ON notification_deliveries (user_id, created_at)');
        $this->addSql('ALTER TABLE notification_deliveries ADD CONSTRAINT notification_deliveries_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE notification_deliveries');
    }
}
