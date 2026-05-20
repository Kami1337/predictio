<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260519133611 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Use binary collation on no_results_search.route_slug so case/accent variants stay distinct';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE no_results_search DROP INDEX UNIQ_no_results_search_route_slug');
        $this->addSql('ALTER TABLE no_results_search MODIFY route_slug VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_no_results_search_route_slug ON no_results_search (route_slug)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE no_results_search DROP INDEX UNIQ_no_results_search_route_slug');
        $this->addSql('ALTER TABLE no_results_search MODIFY route_slug VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_no_results_search_route_slug ON no_results_search (route_slug)');
    }
}
