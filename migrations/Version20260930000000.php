<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260930000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add outbox_message for publishing events to RabbitMQ';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE `outbox_message` (
            `id` VARCHAR(36) NOT NULL,
            `exchange` VARCHAR(64) NOT NULL,
            `routing_key` VARCHAR(255) NOT NULL,
            `payload` LONGTEXT NOT NULL,
            `attempts` INT NOT NULL,
            `last_error` VARCHAR(1000) DEFAULT NULL,
            `created_at` DATETIME NOT NULL,
            `sent_at` DATETIME DEFAULT NULL,
            INDEX `idx_outbox_pending` (`sent_at`, `created_at`),
            PRIMARY KEY(`id`)
        ) DEFAULT CHARACTER SET utf8mb4');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE `outbox_message`');
    }
}
