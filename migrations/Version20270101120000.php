<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * ERP E0b: number ranges and tax codes, and products.stock_qty from DOUBLE to
 * DECIMAL(15,4). Ranges and tax codes are created per workspace when the
 * sales/purchasing module is first switched on (ErpDefaultsProvisioner); no
 * module is on yet, so nothing is seeded here. MySQL converts the existing
 * stock values in place, rounding to four decimals.
 */
final class Version20270101120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'ERP: number_ranges, tax_codes, products.stock_qty as decimal';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE number_ranges (document_type VARCHAR(32) NOT NULL, pattern VARCHAR(64) NOT NULL, reset_policy VARCHAR(16) NOT NULL, start_number INT NOT NULL, next_number INT NOT NULL, current_period VARCHAR(7) DEFAULT '' NOT NULL, id BINARY(16) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, workspace_id BINARY(16) NOT NULL, INDEX IDX_8199B26482D40A1F (workspace_id), UNIQUE INDEX number_range_type_uniq (workspace_id, document_type), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4");
        $this->addSql('CREATE TABLE tax_codes (code VARCHAR(32) NOT NULL, name VARCHAR(120) NOT NULL, country VARCHAR(2) NOT NULL, category VARCHAR(24) NOT NULL, rate_percent NUMERIC(5, 2) NOT NULL, valid_from DATE DEFAULT NULL, valid_to DATE DEFAULT NULL, active TINYINT DEFAULT 1 NOT NULL, accounting_key VARCHAR(8) DEFAULT NULL, position INT DEFAULT 0 NOT NULL, id BINARY(16) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, workspace_id BINARY(16) NOT NULL, INDEX IDX_56D7346C82D40A1F (workspace_id), INDEX tax_code_country_idx (workspace_id, country, category), UNIQUE INDEX tax_code_workspace_code_uniq (workspace_id, code), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE number_ranges ADD CONSTRAINT FK_8199B26482D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE tax_codes ADD CONSTRAINT FK_56D7346C82D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE products CHANGE stock_qty stock_qty NUMERIC(15, 4) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE number_ranges');
        $this->addSql('DROP TABLE tax_codes');
        $this->addSql('ALTER TABLE products CHANGE stock_qty stock_qty DOUBLE PRECISION DEFAULT NULL');
    }
}
