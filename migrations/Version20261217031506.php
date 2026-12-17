<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217031506 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create organizations, client accounts, shops, connections and audit events';
    }

    public function isTransactional(): bool
    {
        // MySQL and MariaDB implicitly commit DDL.
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE activity (id INT AUTO_INCREMENT NOT NULL, created_at DATETIME NOT NULL, action VARCHAR(48) NOT NULL, client_id INT DEFAULT NULL, shop_id INT DEFAULT NULL, actor_id INT DEFAULT NULL, tenant_id INT NOT NULL, INDEX IDX_AC74095A9033212A (tenant_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE app_user (id INT AUTO_INCREMENT NOT NULL, password VARCHAR(255) NOT NULL, email VARCHAR(180) NOT NULL, admin TINYINT NOT NULL, tenant_id INT NOT NULL, client_id INT DEFAULT NULL, UNIQUE INDEX UNIQ_88BDF3E9E7927C74 (email), INDEX IDX_88BDF3E99033212A (tenant_id), INDEX IDX_88BDF3E919EB6921 (client_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE client (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(120) NOT NULL, tenant_id INT NOT NULL, INDEX IDX_C74404559033212A (tenant_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE shop (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(120) NOT NULL, url VARCHAR(255) NOT NULL, client_id INT NOT NULL, INDEX IDX_AC6A4CA219EB6921 (client_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE shop_connection (id VARCHAR(32) NOT NULL, pairing_hash VARCHAR(64) DEFAULT NULL, pairing_expires_at DATETIME DEFAULT NULL, token_hash VARCHAR(64) DEFAULT NULL, revoked_at DATETIME DEFAULT NULL, last_seen_at DATETIME DEFAULT NULL, last_report_sequence INT DEFAULT NULL, report JSON DEFAULT NULL, shop_id INT NOT NULL, UNIQUE INDEX UNIQ_53849E404D16C4DD (shop_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE tenant (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(120) NOT NULL, PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE activity ADD CONSTRAINT FK_AC74095A9033212A FOREIGN KEY (tenant_id) REFERENCES tenant (id)');
        $this->addSql('ALTER TABLE app_user ADD CONSTRAINT FK_88BDF3E99033212A FOREIGN KEY (tenant_id) REFERENCES tenant (id)');
        $this->addSql('ALTER TABLE app_user ADD CONSTRAINT FK_88BDF3E919EB6921 FOREIGN KEY (client_id) REFERENCES client (id)');
        $this->addSql('ALTER TABLE client ADD CONSTRAINT FK_C74404559033212A FOREIGN KEY (tenant_id) REFERENCES tenant (id)');
        $this->addSql('ALTER TABLE shop ADD CONSTRAINT FK_AC6A4CA219EB6921 FOREIGN KEY (client_id) REFERENCES client (id)');
        $this->addSql('ALTER TABLE shop_connection ADD CONSTRAINT FK_53849E404D16C4DD FOREIGN KEY (shop_id) REFERENCES shop (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE activity DROP FOREIGN KEY FK_AC74095A9033212A');
        $this->addSql('ALTER TABLE app_user DROP FOREIGN KEY FK_88BDF3E99033212A');
        $this->addSql('ALTER TABLE app_user DROP FOREIGN KEY FK_88BDF3E919EB6921');
        $this->addSql('ALTER TABLE client DROP FOREIGN KEY FK_C74404559033212A');
        $this->addSql('ALTER TABLE shop DROP FOREIGN KEY FK_AC6A4CA219EB6921');
        $this->addSql('ALTER TABLE shop_connection DROP FOREIGN KEY FK_53849E404D16C4DD');
        $this->addSql('DROP TABLE activity');
        $this->addSql('DROP TABLE app_user');
        $this->addSql('DROP TABLE client');
        $this->addSql('DROP TABLE shop');
        $this->addSql('DROP TABLE shop_connection');
        $this->addSql('DROP TABLE tenant');
    }
}
