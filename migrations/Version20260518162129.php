<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260518162129 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Seed provider "predicthq"';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("INSERT INTO provider (provider_name) SELECT 'predicthq' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM provider WHERE provider_name = 'predicthq')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM provider WHERE provider_name = 'predicthq'");
    }
}
