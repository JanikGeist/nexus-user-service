<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260325140001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Drop role_hierarchy table (moved to nexus-auth)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS `role_hierarchy`');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('CREATE TABLE `role_hierarchy` (
            `id` INT AUTO_INCREMENT NOT NULL,
            `parent_role` VARCHAR(50) NOT NULL,
            `child_role` VARCHAR(50) NOT NULL,
            UNIQUE INDEX `uniq_parent_child` (`parent_role`, `child_role`),
            PRIMARY KEY(`id`)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
    }
}
