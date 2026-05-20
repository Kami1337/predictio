<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260518152637 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add external_id unique nullable to event for idempotent upserts';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE event ADD external_id VARCHAR(64) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_event_external_id ON event (external_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX UNIQ_event_external_id ON event');
        $this->addSql('ALTER TABLE event DROP external_id');
    }
}
