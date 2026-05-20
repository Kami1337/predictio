<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260518153027 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add provider_id FK to event (backfills existing rows to "sofascore")';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE event ADD provider_id INT DEFAULT NULL');
        $this->addSql("INSERT INTO provider (provider_name) SELECT 'sofascore' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM provider WHERE provider_name = 'sofascore')");
        $this->addSql("UPDATE event SET provider_id = (SELECT id FROM provider WHERE provider_name = 'sofascore' LIMIT 1) WHERE provider_id IS NULL");
        $this->addSql('ALTER TABLE event MODIFY provider_id INT NOT NULL');
        $this->addSql('ALTER TABLE event ADD CONSTRAINT FK_event_provider FOREIGN KEY (provider_id) REFERENCES provider (id)');
        $this->addSql('CREATE INDEX IDX_event_provider ON event (provider_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IDX_event_provider ON event');
        $this->addSql('ALTER TABLE event DROP FOREIGN KEY FK_event_provider');
        $this->addSql('ALTER TABLE event DROP provider_id');
    }
}
