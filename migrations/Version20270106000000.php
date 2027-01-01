<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20270106000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'E5a: article unit, GTIN, tax code, variants, price lists';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE price_list_entries (min_quantity NUMERIC(15, 4) NOT NULL, price_minor INT NOT NULL, id BINARY(16) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, price_list_id BINARY(16) NOT NULL, product_id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, UNIQUE INDEX price_list_entry_uniq (price_list_id, product_id, min_quantity), INDEX IDX_56402D55688DED7 (price_list_id), INDEX IDX_56402D54584665A (product_id), INDEX IDX_56402D582D40A1F (workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE price_lists (name VARCHAR(80) NOT NULL, currency VARCHAR(3) NOT NULL, valid_from DATE DEFAULT NULL, valid_to DATE DEFAULT NULL, active TINYINT DEFAULT 1 NOT NULL, id BINARY(16) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, workspace_id BINARY(16) NOT NULL, UNIQUE INDEX price_list_ws_name_uniq (workspace_id, name), INDEX IDX_23EF97C582D40A1F (workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE price_list_entries ADD CONSTRAINT FK_56402D55688DED7 FOREIGN KEY (price_list_id) REFERENCES price_lists (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE price_list_entries ADD CONSTRAINT FK_56402D54584665A FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE price_list_entries ADD CONSTRAINT FK_56402D582D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE price_lists ADD CONSTRAINT FK_23EF97C582D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE customers ADD price_list_id BINARY(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE customers ADD CONSTRAINT FK_62534E215688DED7 FOREIGN KEY (price_list_id) REFERENCES price_lists (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_62534E215688DED7 ON customers (price_list_id)');
        $this->addSql('ALTER TABLE products ADD unit VARCHAR(8) DEFAULT \'C62\' NOT NULL, ADD gtin VARCHAR(14) DEFAULT NULL, ADD tax_code_id BINARY(16) DEFAULT NULL, ADD variant_parent_id BINARY(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE products ADD CONSTRAINT FK_B3BA5A5A66925E1D FOREIGN KEY (tax_code_id) REFERENCES tax_codes (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE products ADD CONSTRAINT FK_B3BA5A5A91861123 FOREIGN KEY (variant_parent_id) REFERENCES products (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX product_variant_parent_idx ON products (variant_parent_id)');
        $this->addSql('CREATE INDEX IDX_B3BA5A5A66925E1D ON products (tax_code_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE price_list_entries DROP FOREIGN KEY FK_56402D55688DED7');
        $this->addSql('ALTER TABLE price_list_entries DROP FOREIGN KEY FK_56402D54584665A');
        $this->addSql('ALTER TABLE price_list_entries DROP FOREIGN KEY FK_56402D582D40A1F');
        $this->addSql('ALTER TABLE price_lists DROP FOREIGN KEY FK_23EF97C582D40A1F');
        $this->addSql('DROP TABLE price_list_entries');
        $this->addSql('DROP TABLE price_lists');
        $this->addSql('ALTER TABLE customers DROP FOREIGN KEY FK_62534E215688DED7');
        $this->addSql('DROP INDEX IDX_62534E215688DED7 ON customers');
        $this->addSql('ALTER TABLE customers DROP price_list_id');
        $this->addSql('ALTER TABLE products DROP FOREIGN KEY FK_B3BA5A5A66925E1D');
        $this->addSql('ALTER TABLE products DROP FOREIGN KEY FK_B3BA5A5A91861123');
        $this->addSql('DROP INDEX product_variant_parent_idx ON products');
        $this->addSql('DROP INDEX IDX_B3BA5A5A66925E1D ON products');
        $this->addSql('ALTER TABLE products DROP unit, DROP gtin, DROP tax_code_id, DROP variant_parent_id');
    }
}
