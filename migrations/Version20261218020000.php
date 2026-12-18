<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261218020000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record ZIP approval and execution attempt for a module update';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE update_plan ADD package_hash VARCHAR(64) DEFAULT NULL, ADD approval_expires_at DATETIME DEFAULT NULL, ADD attempt VARCHAR(32) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE update_plan DROP package_hash, DROP approval_expires_at, DROP attempt');
    }
}
