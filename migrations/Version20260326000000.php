<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260326000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add health_url to service_entry';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `service_entry` ADD `health_url` VARCHAR(255) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `service_entry` DROP COLUMN `health_url`');
    }
}
