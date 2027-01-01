<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** ERP E2b: incoming e-invoices. */
final class Version20270101210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'ERP E2b: incoming_invoices';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE incoming_invoices (status VARCHAR(10) NOT NULL, document_number VARCHAR(100) NOT NULL, type_code VARCHAR(3) NOT NULL, issue_date DATE NOT NULL, due_date DATE DEFAULT NULL, currency VARCHAR(3) NOT NULL, net_minor BIGINT NOT NULL, tax_minor BIGINT NOT NULL, gross_minor BIGINT NOT NULL, due_payable_minor BIGINT NOT NULL, seller_name VARCHAR(200) NOT NULL, seller_vat_id VARCHAR(40) DEFAULT NULL, seller_tax_number VARCHAR(40) DEFAULT NULL, seller_key VARCHAR(200) NOT NULL, payee_iban VARCHAR(34) DEFAULT NULL, payment_reference VARCHAR(140) DEFAULT NULL, buyer_reference VARCHAR(200) DEFAULT NULL, payment_terms VARCHAR(500) DEFAULT NULL, profile VARCHAR(200) NOT NULL, syntax VARCHAR(3) NOT NULL, line_items JSON NOT NULL, tax_breakdown JSON NOT NULL, warnings JSON NOT NULL, original_path VARCHAR(255) NOT NULL, original_filename VARCHAR(255) NOT NULL, original_mime_type VARCHAR(100) NOT NULL, original_checksum VARCHAR(64) NOT NULL, note LONGTEXT DEFAULT NULL, decided_at DATETIME DEFAULT NULL, rejection_reason VARCHAR(500) DEFAULT NULL, id BINARY(16) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, supplier_id BINARY(16) DEFAULT NULL, source_event_id BINARY(16) DEFAULT NULL, decided_by_id BINARY(16) DEFAULT NULL, created_by_user_id BINARY(16) DEFAULT NULL, updated_by_user_id BINARY(16) DEFAULT NULL, workspace_id BINARY(16) NOT NULL, INDEX incoming_invoice_list_idx (workspace_id, status, issue_date), UNIQUE INDEX incoming_invoice_uniq (workspace_id, seller_key, document_number), INDEX IDX_242E7DD22ADD6D8C (supplier_id), INDEX IDX_242E7DD232D7DE59 (source_event_id), INDEX IDX_242E7DD2E26B496B (decided_by_id), INDEX IDX_242E7DD27D182D95 (created_by_user_id), INDEX IDX_242E7DD22793CC5E (updated_by_user_id), INDEX IDX_242E7DD282D40A1F (workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE incoming_invoices ADD CONSTRAINT FK_242E7DD22ADD6D8C FOREIGN KEY (supplier_id) REFERENCES customers (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE incoming_invoices ADD CONSTRAINT FK_242E7DD232D7DE59 FOREIGN KEY (source_event_id) REFERENCES inbound_events (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE incoming_invoices ADD CONSTRAINT FK_242E7DD2E26B496B FOREIGN KEY (decided_by_id) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE incoming_invoices ADD CONSTRAINT FK_242E7DD27D182D95 FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE incoming_invoices ADD CONSTRAINT FK_242E7DD22793CC5E FOREIGN KEY (updated_by_user_id) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE incoming_invoices ADD CONSTRAINT FK_242E7DD282D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE incoming_invoices');
    }
}
