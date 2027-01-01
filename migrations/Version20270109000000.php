<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20270109000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'ERP E5d: stocktakes';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE stocktake_lines (expected NUMERIC(15, 4) NOT NULL, counted NUMERIC(15, 4) DEFAULT NULL, counted_at DATETIME DEFAULT NULL, booked NUMERIC(15, 4) DEFAULT NULL, id BINARY(16) NOT NULL, stocktake_id BINARY(16) NOT NULL, product_id BINARY(16) NOT NULL, counted_by_id BINARY(16) DEFAULT NULL, workspace_id BINARY(16) NOT NULL, UNIQUE INDEX stocktake_line_product_uniq (stocktake_id, product_id), INDEX IDX_A2C58180EEC9FE3 (stocktake_id), INDEX IDX_A2C581804584665A (product_id), INDEX IDX_A2C581807D70F0D2 (counted_by_id), INDEX IDX_A2C5818082D40A1F (workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE stocktakes (status VARCHAR(10) NOT NULL, note VARCHAR(500) DEFAULT NULL, counted_on DATE DEFAULT NULL, created_at DATETIME NOT NULL, posted_at DATETIME DEFAULT NULL, id BINARY(16) NOT NULL, warehouse_id BINARY(16) NOT NULL, created_by_id BINARY(16) DEFAULT NULL, posted_by_id BINARY(16) DEFAULT NULL, workspace_id BINARY(16) NOT NULL, INDEX stocktake_ws_status_idx (workspace_id, status), INDEX IDX_98D1920E5080ECDE (warehouse_id), INDEX IDX_98D1920EB03A8386 (created_by_id), INDEX IDX_98D1920E5A6D2235 (posted_by_id), INDEX IDX_98D1920E82D40A1F (workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE stocktake_lines ADD CONSTRAINT FK_A2C58180EEC9FE3 FOREIGN KEY (stocktake_id) REFERENCES stocktakes (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE stocktake_lines ADD CONSTRAINT FK_A2C581804584665A FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE stocktake_lines ADD CONSTRAINT FK_A2C581807D70F0D2 FOREIGN KEY (counted_by_id) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE stocktake_lines ADD CONSTRAINT FK_A2C5818082D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE stocktakes ADD CONSTRAINT FK_98D1920E5080ECDE FOREIGN KEY (warehouse_id) REFERENCES warehouses (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE stocktakes ADD CONSTRAINT FK_98D1920EB03A8386 FOREIGN KEY (created_by_id) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE stocktakes ADD CONSTRAINT FK_98D1920E5A6D2235 FOREIGN KEY (posted_by_id) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE stocktakes ADD CONSTRAINT FK_98D1920E82D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE stock_movements ADD stocktake_id BINARY(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE stock_movements ADD CONSTRAINT FK_A0BE93C9EEC9FE3 FOREIGN KEY (stocktake_id) REFERENCES stocktakes (id) ON DELETE RESTRICT');
        $this->addSql('CREATE INDEX IDX_A0BE93C9EEC9FE3 ON stock_movements (stocktake_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE stocktake_lines DROP FOREIGN KEY FK_A2C58180EEC9FE3');
        $this->addSql('ALTER TABLE stocktake_lines DROP FOREIGN KEY FK_A2C581804584665A');
        $this->addSql('ALTER TABLE stocktake_lines DROP FOREIGN KEY FK_A2C581807D70F0D2');
        $this->addSql('ALTER TABLE stocktake_lines DROP FOREIGN KEY FK_A2C5818082D40A1F');
        $this->addSql('ALTER TABLE stocktakes DROP FOREIGN KEY FK_98D1920E5080ECDE');
        $this->addSql('ALTER TABLE stocktakes DROP FOREIGN KEY FK_98D1920EB03A8386');
        $this->addSql('ALTER TABLE stocktakes DROP FOREIGN KEY FK_98D1920E5A6D2235');
        $this->addSql('ALTER TABLE stocktakes DROP FOREIGN KEY FK_98D1920E82D40A1F');
        $this->addSql('DROP TABLE stocktake_lines');
        $this->addSql('DROP TABLE stocktakes');
        $this->addSql('ALTER TABLE stock_movements DROP FOREIGN KEY FK_A0BE93C9EEC9FE3');
        $this->addSql('DROP INDEX IDX_A0BE93C9EEC9FE3 ON stock_movements');
        $this->addSql('ALTER TABLE stock_movements DROP stocktake_id');
    }
}
