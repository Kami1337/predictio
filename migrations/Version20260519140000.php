<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260519140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Update password for admin@traveling.com';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE `user` SET password = '\$2y\$13\$dha3lq0wXhCffqhRSh1b5.daQlBp8tV857I23XuxoGsz9p1jRZRym' WHERE email = 'admin@traveling.com'");
    }

    public function down(Schema $schema): void
    {
        $this->warnIf(true, 'Cannot reverse a password update — previous hash is unknown.');
    }
}
