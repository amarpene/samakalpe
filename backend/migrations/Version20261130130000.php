<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store user-visible notifications for account and financial activity events.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE user_notifications (id UUID NOT NULL, user_id UUID NOT NULL, event_key VARCHAR(255) NOT NULL, title VARCHAR(180) NOT NULL, message TEXT NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP, read_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY(id))');
        $this->addSql('CREATE UNIQUE INDEX user_notifications_event_unique ON user_notifications (user_id, event_key)');
        $this->addSql('CREATE INDEX user_notifications_recent_idx ON user_notifications (user_id, created_at)');
        $this->addSql('ALTER TABLE user_notifications ADD CONSTRAINT user_notifications_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE user_notifications');
    }
}
