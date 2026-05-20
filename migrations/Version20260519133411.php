<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260519133411 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Reshape no_results_search: drop station FKs, store route_slug + city/country + search_count';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS no_results_search');
        $this->addSql(<<<'SQL'
            CREATE TABLE no_results_search (
                id INT AUTO_INCREMENT NOT NULL,
                route_slug VARCHAR(255) NOT NULL,
                from_city VARCHAR(255) DEFAULT NULL,
                to_city VARCHAR(255) DEFAULT NULL,
                from_country VARCHAR(255) DEFAULT NULL,
                to_country VARCHAR(255) DEFAULT NULL,
                search_count INT NOT NULL,
                UNIQUE INDEX UNIQ_no_results_search_route_slug (route_slug),
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE no_results_search');
    }
}
