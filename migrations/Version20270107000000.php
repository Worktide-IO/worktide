<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20270107000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'ERP E5b: warehouses, stock journal and levels, products.stock_tracked';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE stock_levels (quantity NUMERIC(15, 4) NOT NULL, updated_at DATETIME NOT NULL, id BINARY(16) NOT NULL, product_id BINARY(16) NOT NULL, warehouse_id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, UNIQUE INDEX stock_level_product_warehouse_uniq (product_id, warehouse_id), INDEX IDX_550CB68F4584665A (product_id), INDEX IDX_550CB68F5080ECDE (warehouse_id), INDEX IDX_550CB68F82D40A1F (workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE stock_movements (quantity NUMERIC(15, 4) NOT NULL, level_after NUMERIC(15, 4) NOT NULL, reason VARCHAR(20) NOT NULL, booked_on DATE NOT NULL, transfer_id BINARY(16) DEFAULT NULL, note VARCHAR(500) DEFAULT NULL, created_at DATETIME NOT NULL, id BINARY(16) NOT NULL, product_id BINARY(16) NOT NULL, warehouse_id BINARY(16) NOT NULL, document_id BINARY(16) DEFAULT NULL, created_by_id BINARY(16) DEFAULT NULL, workspace_id BINARY(16) NOT NULL, INDEX stock_movement_product_idx (product_id, created_at), INDEX stock_movement_transfer_idx (transfer_id), INDEX IDX_A0BE93C94584665A (product_id), INDEX IDX_A0BE93C95080ECDE (warehouse_id), INDEX IDX_A0BE93C9C33F7837 (document_id), INDEX IDX_A0BE93C9B03A8386 (created_by_id), INDEX IDX_A0BE93C982D40A1F (workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE warehouses (name VARCHAR(80) NOT NULL, code VARCHAR(12) NOT NULL, is_default TINYINT DEFAULT 0 NOT NULL, active TINYINT DEFAULT 1 NOT NULL, id BINARY(16) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, workspace_id BINARY(16) NOT NULL, UNIQUE INDEX warehouse_ws_code_uniq (workspace_id, code), INDEX IDX_AFE9C2B782D40A1F (workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE stock_levels ADD CONSTRAINT FK_550CB68F4584665A FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE stock_levels ADD CONSTRAINT FK_550CB68F5080ECDE FOREIGN KEY (warehouse_id) REFERENCES warehouses (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE stock_levels ADD CONSTRAINT FK_550CB68F82D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE stock_movements ADD CONSTRAINT FK_A0BE93C94584665A FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE stock_movements ADD CONSTRAINT FK_A0BE93C95080ECDE FOREIGN KEY (warehouse_id) REFERENCES warehouses (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE stock_movements ADD CONSTRAINT FK_A0BE93C9C33F7837 FOREIGN KEY (document_id) REFERENCES business_documents (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE stock_movements ADD CONSTRAINT FK_A0BE93C9B03A8386 FOREIGN KEY (created_by_id) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE stock_movements ADD CONSTRAINT FK_A0BE93C982D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE warehouses ADD CONSTRAINT FK_AFE9C2B782D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE products ADD stock_tracked TINYINT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE stock_levels DROP FOREIGN KEY FK_550CB68F4584665A');
        $this->addSql('ALTER TABLE stock_levels DROP FOREIGN KEY FK_550CB68F5080ECDE');
        $this->addSql('ALTER TABLE stock_levels DROP FOREIGN KEY FK_550CB68F82D40A1F');
        $this->addSql('ALTER TABLE stock_movements DROP FOREIGN KEY FK_A0BE93C94584665A');
        $this->addSql('ALTER TABLE stock_movements DROP FOREIGN KEY FK_A0BE93C95080ECDE');
        $this->addSql('ALTER TABLE stock_movements DROP FOREIGN KEY FK_A0BE93C9C33F7837');
        $this->addSql('ALTER TABLE stock_movements DROP FOREIGN KEY FK_A0BE93C9B03A8386');
        $this->addSql('ALTER TABLE stock_movements DROP FOREIGN KEY FK_A0BE93C982D40A1F');
        $this->addSql('ALTER TABLE warehouses DROP FOREIGN KEY FK_AFE9C2B782D40A1F');
        $this->addSql('DROP TABLE stock_levels');
        $this->addSql('DROP TABLE stock_movements');
        $this->addSql('DROP TABLE warehouses');
        $this->addSql('ALTER TABLE products DROP stock_tracked');
    }
}
