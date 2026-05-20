<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260520100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create event_route_cache table for MCP trip data';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE event_route_cache (
            event_id INT NOT NULL,
            data     JSON NOT NULL,
            created_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\',
            PRIMARY KEY (event_id),
            CONSTRAINT FK_event_route_cache_event FOREIGN KEY (event_id) REFERENCES event (id) ON DELETE CASCADE
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE event_route_cache');
    }
}
