<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20270101160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'E1: business documents (sales), lines, company profile';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE business_document_lines (line_type VARCHAR(8) NOT NULL, position INT DEFAULT 0 NOT NULL, sku VARCHAR(64) DEFAULT NULL, name VARCHAR(255) NOT NULL, description LONGTEXT DEFAULT NULL, quantity NUMERIC(15, 4) DEFAULT \'1.0000\' NOT NULL, unit VARCHAR(8) DEFAULT \'C62\' NOT NULL, unit_price_net NUMERIC(19, 4) DEFAULT \'0.0000\' NOT NULL, discount_percent NUMERIC(5, 2) DEFAULT NULL, tax_category VARCHAR(20) DEFAULT NULL, tax_rate_percent NUMERIC(5, 2) DEFAULT NULL, net_minor BIGINT DEFAULT 0 NOT NULL, id BINARY(16) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, document_id BINARY(16) NOT NULL, product_id BINARY(16) DEFAULT NULL, tax_code_id BINARY(16) DEFAULT NULL, source_line_id BINARY(16) DEFAULT NULL, workspace_id BINARY(16) NOT NULL, INDEX business_document_line_doc_idx (document_id, position), INDEX IDX_AC9718C2C33F7837 (document_id), INDEX IDX_AC9718C24584665A (product_id), INDEX IDX_AC9718C266925E1D (tax_code_id), INDEX IDX_AC9718C24A4CD2A (source_line_id), INDEX IDX_AC9718C282D40A1F (workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE business_documents (type VARCHAR(20) NOT NULL, status VARCHAR(12) NOT NULL, number VARCHAR(40) DEFAULT NULL, document_date DATE NOT NULL, service_date DATE DEFAULT NULL, due_date DATE DEFAULT NULL, currency VARCHAR(3) NOT NULL, billing_address JSON DEFAULT NULL, shipping_address JSON DEFAULT NULL, subject VARCHAR(200) DEFAULT NULL, customer_reference VARCHAR(100) DEFAULT NULL, intro_text LONGTEXT DEFAULT NULL, closing_text LONGTEXT DEFAULT NULL, net_minor BIGINT DEFAULT 0 NOT NULL, tax_minor BIGINT DEFAULT 0 NOT NULL, gross_minor BIGINT DEFAULT 0 NOT NULL, tax_breakdown JSON NOT NULL, seller_snapshot JSON DEFAULT NULL, customer_snapshot JSON DEFAULT NULL, payment_term_text LONGTEXT DEFAULT NULL, posted_at DATETIME DEFAULT NULL, content_hash VARCHAR(64) DEFAULT NULL, cancelled_at DATETIME DEFAULT NULL, id BINARY(16) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, customer_id BINARY(16) NOT NULL, project_id BINARY(16) DEFAULT NULL, payment_term_id BINARY(16) DEFAULT NULL, source_id BINARY(16) DEFAULT NULL, corrects_id BINARY(16) DEFAULT NULL, posted_by_id BINARY(16) DEFAULT NULL, created_by_user_id BINARY(16) DEFAULT NULL, updated_by_user_id BINARY(16) DEFAULT NULL, workspace_id BINARY(16) NOT NULL, INDEX business_document_list_idx (workspace_id, type, status, document_date), INDEX business_document_customer_idx (customer_id, document_date), UNIQUE INDEX business_document_number_uniq (workspace_id, type, number), INDEX IDX_BBD474F79395C3F3 (customer_id), INDEX IDX_BBD474F7166D1F9C (project_id), INDEX IDX_BBD474F717653B16 (payment_term_id), INDEX IDX_BBD474F7953C1C61 (source_id), INDEX IDX_BBD474F794B287F (corrects_id), INDEX IDX_BBD474F75A6D2235 (posted_by_id), INDEX IDX_BBD474F77D182D95 (created_by_user_id), INDEX IDX_BBD474F72793CC5E (updated_by_user_id), INDEX IDX_BBD474F782D40A1F (workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE company_profiles (legal_name VARCHAR(200) NOT NULL, address_line1 VARCHAR(200) NOT NULL, address_line2 VARCHAR(200) DEFAULT NULL, zip VARCHAR(16) NOT NULL, city VARCHAR(120) NOT NULL, country VARCHAR(2) NOT NULL, vat_id VARCHAR(20) DEFAULT NULL, tax_number VARCHAR(40) DEFAULT NULL, base_currency VARCHAR(3) NOT NULL, iban VARCHAR(34) DEFAULT NULL, bic VARCHAR(11) DEFAULT NULL, bank_name VARCHAR(120) DEFAULT NULL, email VARCHAR(180) DEFAULT NULL, phone VARCHAR(60) DEFAULT NULL, website VARCHAR(200) DEFAULT NULL, register_entry VARCHAR(200) DEFAULT NULL, managing_directors VARCHAR(200) DEFAULT NULL, is_small_business TINYINT DEFAULT 0 NOT NULL, id BINARY(16) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, workspace_id BINARY(16) NOT NULL, UNIQUE INDEX company_profile_workspace_uniq (workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE business_document_lines ADD CONSTRAINT FK_AC9718C2C33F7837 FOREIGN KEY (document_id) REFERENCES business_documents (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE business_document_lines ADD CONSTRAINT FK_AC9718C24584665A FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE business_document_lines ADD CONSTRAINT FK_AC9718C266925E1D FOREIGN KEY (tax_code_id) REFERENCES tax_codes (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE business_document_lines ADD CONSTRAINT FK_AC9718C24A4CD2A FOREIGN KEY (source_line_id) REFERENCES business_document_lines (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE business_document_lines ADD CONSTRAINT FK_AC9718C282D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE business_documents ADD CONSTRAINT FK_BBD474F79395C3F3 FOREIGN KEY (customer_id) REFERENCES customers (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE business_documents ADD CONSTRAINT FK_BBD474F7166D1F9C FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE business_documents ADD CONSTRAINT FK_BBD474F717653B16 FOREIGN KEY (payment_term_id) REFERENCES payment_terms (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE business_documents ADD CONSTRAINT FK_BBD474F7953C1C61 FOREIGN KEY (source_id) REFERENCES business_documents (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE business_documents ADD CONSTRAINT FK_BBD474F794B287F FOREIGN KEY (corrects_id) REFERENCES business_documents (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE business_documents ADD CONSTRAINT FK_BBD474F75A6D2235 FOREIGN KEY (posted_by_id) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE business_documents ADD CONSTRAINT FK_BBD474F77D182D95 FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE business_documents ADD CONSTRAINT FK_BBD474F72793CC5E FOREIGN KEY (updated_by_user_id) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE business_documents ADD CONSTRAINT FK_BBD474F782D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE company_profiles ADD CONSTRAINT FK_93A7905D82D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE business_document_lines DROP FOREIGN KEY FK_AC9718C2C33F7837');
        $this->addSql('ALTER TABLE business_document_lines DROP FOREIGN KEY FK_AC9718C24584665A');
        $this->addSql('ALTER TABLE business_document_lines DROP FOREIGN KEY FK_AC9718C266925E1D');
        $this->addSql('ALTER TABLE business_document_lines DROP FOREIGN KEY FK_AC9718C24A4CD2A');
        $this->addSql('ALTER TABLE business_document_lines DROP FOREIGN KEY FK_AC9718C282D40A1F');
        $this->addSql('ALTER TABLE business_documents DROP FOREIGN KEY FK_BBD474F79395C3F3');
        $this->addSql('ALTER TABLE business_documents DROP FOREIGN KEY FK_BBD474F7166D1F9C');
        $this->addSql('ALTER TABLE business_documents DROP FOREIGN KEY FK_BBD474F717653B16');
        $this->addSql('ALTER TABLE business_documents DROP FOREIGN KEY FK_BBD474F7953C1C61');
        $this->addSql('ALTER TABLE business_documents DROP FOREIGN KEY FK_BBD474F794B287F');
        $this->addSql('ALTER TABLE business_documents DROP FOREIGN KEY FK_BBD474F75A6D2235');
        $this->addSql('ALTER TABLE business_documents DROP FOREIGN KEY FK_BBD474F77D182D95');
        $this->addSql('ALTER TABLE business_documents DROP FOREIGN KEY FK_BBD474F72793CC5E');
        $this->addSql('ALTER TABLE business_documents DROP FOREIGN KEY FK_BBD474F782D40A1F');
        $this->addSql('ALTER TABLE company_profiles DROP FOREIGN KEY FK_93A7905D82D40A1F');
        $this->addSql('DROP TABLE business_document_lines');
        $this->addSql('DROP TABLE business_documents');
        $this->addSql('DROP TABLE company_profiles');
    }
}
