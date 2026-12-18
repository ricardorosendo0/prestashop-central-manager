<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261218010000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record module and theme update plans for a shop';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE update_plan (id INT AUTO_INCREMENT NOT NULL, status VARCHAR(16) NOT NULL, closed_at DATETIME DEFAULT NULL, kind VARCHAR(12) NOT NULL, component VARCHAR(96) NOT NULL, current_version VARCHAR(64) NOT NULL, target_version VARCHAR(64) NOT NULL, source VARCHAR(12) NOT NULL, created_at DATETIME NOT NULL, shop_id INT NOT NULL, INDEX idx_update_plan_shop_status (shop_id, status), PRIMARY KEY (id), CONSTRAINT fk_update_plan_shop FOREIGN KEY (shop_id) REFERENCES shop (id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE update_plan');
    }
}
