<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260519121708 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create event_aggregation table (long format: poi × day × category × provider)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE event_aggregation (
                id INT AUTO_INCREMENT NOT NULL,
                poi_id INT NOT NULL,
                event_category_id INT NOT NULL,
                provider_id INT NOT NULL,
                aggregation_date DATE NOT NULL,
                event_count INT DEFAULT 0 NOT NULL,
                attendance_sum INT DEFAULT 0 NOT NULL,
                transportation_spend_usd NUMERIC(15, 2) DEFAULT NULL,
                collected_at DATETIME NOT NULL,
                UNIQUE INDEX uniq_event_agg (poi_id, event_category_id, provider_id, aggregation_date),
                INDEX idx_event_agg_date (aggregation_date),
                INDEX IDX_event_agg_poi (poi_id),
                INDEX IDX_event_agg_category (event_category_id),
                INDEX IDX_event_agg_provider (provider_id),
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);

        $this->addSql('ALTER TABLE event_aggregation ADD CONSTRAINT FK_event_agg_poi FOREIGN KEY (poi_id) REFERENCES poi (id)');
        $this->addSql('ALTER TABLE event_aggregation ADD CONSTRAINT FK_event_agg_category FOREIGN KEY (event_category_id) REFERENCES event_category (id)');
        $this->addSql('ALTER TABLE event_aggregation ADD CONSTRAINT FK_event_agg_provider FOREIGN KEY (provider_id) REFERENCES provider (id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE event_aggregation DROP FOREIGN KEY FK_event_agg_poi');
        $this->addSql('ALTER TABLE event_aggregation DROP FOREIGN KEY FK_event_agg_category');
        $this->addSql('ALTER TABLE event_aggregation DROP FOREIGN KEY FK_event_agg_provider');
        $this->addSql('DROP TABLE event_aggregation');
    }
}
