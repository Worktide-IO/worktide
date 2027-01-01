<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20270110000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'ERP E6a: supplier products, reorder point';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE supplier_products (supplier_sku VARCHAR(64) DEFAULT NULL, purchase_price_net NUMERIC(19, 4) DEFAULT NULL, currency VARCHAR(3) NOT NULL, min_order_quantity NUMERIC(15, 4) DEFAULT NULL, pack_size NUMERIC(15, 4) DEFAULT NULL, lead_time_days SMALLINT DEFAULT NULL, preferred TINYINT NOT NULL, id BINARY(16) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, product_id BINARY(16) NOT NULL, supplier_id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, UNIQUE INDEX supplier_product_uniq (product_id, supplier_id), INDEX IDX_3E3332DB4584665A (product_id), INDEX IDX_3E3332DB2ADD6D8C (supplier_id), INDEX IDX_3E3332DB82D40A1F (workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE supplier_products ADD CONSTRAINT FK_3E3332DB4584665A FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE supplier_products ADD CONSTRAINT FK_3E3332DB2ADD6D8C FOREIGN KEY (supplier_id) REFERENCES customers (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE supplier_products ADD CONSTRAINT FK_3E3332DB82D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE products ADD reorder_point NUMERIC(15, 4) DEFAULT NULL, ADD reorder_quantity NUMERIC(15, 4) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE supplier_products DROP FOREIGN KEY FK_3E3332DB4584665A');
        $this->addSql('ALTER TABLE supplier_products DROP FOREIGN KEY FK_3E3332DB2ADD6D8C');
        $this->addSql('ALTER TABLE supplier_products DROP FOREIGN KEY FK_3E3332DB82D40A1F');
        $this->addSql('DROP TABLE supplier_products');
        $this->addSql('ALTER TABLE products DROP reorder_point, DROP reorder_quantity');
    }
}
