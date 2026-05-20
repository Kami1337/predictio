<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260518170500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Seed default admin user credentials (admin/admin)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("INSERT INTO `user` (email, roles, password) SELECT 'admin@traveling.com', '[\"ROLE_ADMIN\"]', '$2y$10$/JnXSRZcPQZ7caHKSuQHQeEj3KY0MY2LEFXk/UE9fUtlPo8z.Nfba' WHERE NOT EXISTS (SELECT 1 FROM `user` WHERE email = 'admin@traveling.com')");
        $this->addSql("UPDATE `user` SET roles='[\"ROLE_ADMIN\"]', password='$2y$10$/JnXSRZcPQZ7caHKSuQHQeEj3KY0MY2LEFXk/UE9fUtlPo8z.Nfba' WHERE email='admin'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM `user` WHERE email='admin'");
    }
}

