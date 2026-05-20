<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260518145010 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create poi table with FK to country';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE poi (
                id INT AUTO_INCREMENT NOT NULL,
                country_id INT NOT NULL,
                poi_name VARCHAR(255) NOT NULL,
                latitude DOUBLE PRECISION NOT NULL,
                longitude DOUBLE PRECISION NOT NULL,
                radius_km INT NOT NULL,
                INDEX IDX_poi_country (country_id),
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);

        $this->addSql('ALTER TABLE poi ADD CONSTRAINT FK_poi_country FOREIGN KEY (country_id) REFERENCES country (id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE poi DROP FOREIGN KEY FK_poi_country');
        $this->addSql('DROP TABLE poi');
    }
}
