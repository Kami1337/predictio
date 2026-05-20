<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260518151108 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create event table (FK to location and event_category)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE event (
                id INT AUTO_INCREMENT NOT NULL,
                location_id INT NOT NULL,
                event_category_id INT NOT NULL,
                start_datetime DATETIME NOT NULL,
                projected_attendance INT DEFAULT NULL,
                INDEX IDX_event_location (location_id),
                INDEX IDX_event_category (event_category_id),
                INDEX IDX_event_start_datetime (start_datetime),
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);

        $this->addSql('ALTER TABLE event ADD CONSTRAINT FK_event_location FOREIGN KEY (location_id) REFERENCES location (id)');
        $this->addSql('ALTER TABLE event ADD CONSTRAINT FK_event_category FOREIGN KEY (event_category_id) REFERENCES event_category (id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE event DROP FOREIGN KEY FK_event_location');
        $this->addSql('ALTER TABLE event DROP FOREIGN KEY FK_event_category');
        $this->addSql('DROP TABLE event');
    }
}
