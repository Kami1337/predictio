<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260518145427 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create location table with FK to poi';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE location (
                id INT AUTO_INCREMENT NOT NULL,
                poi_id INT NOT NULL,
                location_name VARCHAR(255) NOT NULL,
                latitude DOUBLE PRECISION NOT NULL,
                longitude DOUBLE PRECISION NOT NULL,
                INDEX IDX_location_poi (poi_id),
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);

        $this->addSql('ALTER TABLE location ADD CONSTRAINT FK_location_poi FOREIGN KEY (poi_id) REFERENCES poi (id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE location DROP FOREIGN KEY FK_location_poi');
        $this->addSql('DROP TABLE location');
    }
}
