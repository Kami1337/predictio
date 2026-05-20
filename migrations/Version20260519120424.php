<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260519120424 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add event_name (nullable varchar) to event';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE event ADD event_name VARCHAR(255) DEFAULT NULL AFTER provider_id');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE event DROP event_name');
    }
}
