<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260518144031 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create country table with name and ISO 3166-1 alpha-2/alpha-3 columns';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE country (
                id INT AUTO_INCREMENT NOT NULL,
                country_name VARCHAR(255) NOT NULL,
                country_iso_1 VARCHAR(2) DEFAULT NULL,
                country_iso_2 VARCHAR(3) DEFAULT NULL,
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE country');
    }
}
