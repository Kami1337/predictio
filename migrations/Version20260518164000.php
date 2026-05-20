<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260518164000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create user table for form-login authentication';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE `user` (id INT AUTO_INCREMENT NOT NULL, email VARCHAR(180) NOT NULL, roles JSON NOT NULL, password VARCHAR(255) NOT NULL, UNIQUE INDEX uniq_user_email (email), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql("INSERT INTO `user` (email, roles, password) VALUES ('admin', '[\"ROLE_ADMIN\"]', '$2y$10$/JnXSRZcPQZ7caHKSuQHQeEj3KY0MY2LEFXk/UE9fUtlPo8z.Nfba')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE `user`');
    }
}


