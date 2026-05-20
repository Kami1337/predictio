<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260519093002 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create route table with two FKs to poi (from_station_id, to_station_id)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE route (
                id INT AUTO_INCREMENT NOT NULL,
                from_station_id INT NOT NULL,
                to_station_id INT NOT NULL,
                from_station_name VARCHAR(255) NOT NULL,
                to_station_name VARCHAR(255) NOT NULL,
                booking_count INT NOT NULL,
                INDEX IDX_route_from_station (from_station_id),
                INDEX IDX_route_to_station (to_station_id),
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);

        $this->addSql('ALTER TABLE route ADD CONSTRAINT FK_route_from_station FOREIGN KEY (from_station_id) REFERENCES poi (id)');
        $this->addSql('ALTER TABLE route ADD CONSTRAINT FK_route_to_station FOREIGN KEY (to_station_id) REFERENCES poi (id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE route DROP FOREIGN KEY FK_route_from_station');
        $this->addSql('ALTER TABLE route DROP FOREIGN KEY FK_route_to_station');
        $this->addSql('DROP TABLE route');
    }
}
