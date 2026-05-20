<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260518163549 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Seed provider "visit_europe"';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("INSERT INTO provider (provider_name) SELECT 'visit_europe' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM provider WHERE provider_name = 'visit_europe')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM provider WHERE provider_name = 'visit_europe'");
    }
}
