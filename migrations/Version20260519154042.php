<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260519154042 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create event_marketing_insight cache table';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE event_marketing_insight (
                id INT AUTO_INCREMENT NOT NULL,
                event_id INT NOT NULL,
                route_id INT NOT NULL,
                payload JSON NOT NULL,
                predicted_revenue DOUBLE PRECISION NOT NULL,
                computed_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
                UNIQUE INDEX UNIQ_emi_event_route (event_id, route_id),
                INDEX IDX_emi_event (event_id),
                INDEX IDX_emi_route (route_id),
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);

        $this->addSql('ALTER TABLE event_marketing_insight ADD CONSTRAINT FK_emi_event FOREIGN KEY (event_id) REFERENCES event (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE event_marketing_insight ADD CONSTRAINT FK_emi_route FOREIGN KEY (route_id) REFERENCES route (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE event_marketing_insight DROP FOREIGN KEY FK_emi_event');
        $this->addSql('ALTER TABLE event_marketing_insight DROP FOREIGN KEY FK_emi_route');
        $this->addSql('DROP TABLE event_marketing_insight');
    }
}
