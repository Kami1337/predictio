<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20260519093824 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE event MODIFY external_id VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL');
        $this->addSql('ALTER TABLE event ADD name VARCHAR(255) DEFAULT NULL');


    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE event MODIFY external_id VARCHAR(64) DEFAULT NULL');
        $this->addSql('ALTER TABLE event DROP name');

    }
}
