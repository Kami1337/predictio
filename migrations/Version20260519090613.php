<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20260519090613 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Seed provider "ticketmaster"';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("INSERT INTO provider (provider_name) SELECT 'ticketmaster' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM provider WHERE provider_name = 'ticketmaster')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM provider WHERE provider_name = 'ticketmaster'");
    }
}
