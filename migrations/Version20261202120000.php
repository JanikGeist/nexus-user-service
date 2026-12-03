<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Unique index on user.username (lookup key for sharing and the admin list sort)';
    }

    public function up(Schema $schema): void
    {
        // Duplicates would make the ALTER fail halfway through a deploy; stop
        // first. Only the count: deploy logs are public, usernames are not.
        $duplicates = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM (SELECT `username` FROM `user` GROUP BY `username` HAVING COUNT(*) > 1) AS d',
        );
        $this->abortIf(
            $duplicates > 0,
            sprintf('%d username(s) are used by more than one user; resolve them before the unique index', $duplicates),
        );

        // A secondary index build runs in place without blocking reads or writes.
        $this->addSql('ALTER TABLE `user` ADD UNIQUE INDEX `uniq_username` (`username`)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `user` DROP INDEX `uniq_username`');
    }
}
