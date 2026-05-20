<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260519123759 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add poi.external_id (unique) and make poi.latitude/longitude nullable';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE poi ADD external_id VARCHAR(64) DEFAULT NULL');
        $this->addSql('ALTER TABLE poi MODIFY latitude DOUBLE PRECISION DEFAULT NULL');
        $this->addSql('ALTER TABLE poi MODIFY longitude DOUBLE PRECISION DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_poi_external_id ON poi (external_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX UNIQ_poi_external_id ON poi');
        $this->addSql('ALTER TABLE poi DROP external_id');
        $this->addSql('ALTER TABLE poi MODIFY latitude DOUBLE PRECISION NOT NULL');
        $this->addSql('ALTER TABLE poi MODIFY longitude DOUBLE PRECISION NOT NULL');
    }
}
