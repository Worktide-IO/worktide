<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20270102000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Payments, allocations and open amounts on invoices and credit notes (ERP E4a)';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE payment_allocations (amount_minor BIGINT NOT NULL, id BINARY(16) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, payment_id BINARY(16) NOT NULL, document_id BINARY(16) NOT NULL, created_by_user_id BINARY(16) DEFAULT NULL, updated_by_user_id BINARY(16) DEFAULT NULL, workspace_id BINARY(16) NOT NULL, INDEX payment_allocation_document_idx (document_id), INDEX IDX_366592244C3A3BB (payment_id), INDEX IDX_366592247D182D95 (created_by_user_id), INDEX IDX_366592242793CC5E (updated_by_user_id), INDEX IDX_3665922482D40A1F (workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE payments (amount_minor BIGINT NOT NULL, currency VARCHAR(3) NOT NULL, received_on DATE NOT NULL, method VARCHAR(20) NOT NULL, reference VARCHAR(500) DEFAULT NULL, payer_name VARCHAR(160) DEFAULT NULL, note LONGTEXT DEFAULT NULL, allocated_minor BIGINT DEFAULT 0 NOT NULL, id BINARY(16) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, customer_id BINARY(16) DEFAULT NULL, created_by_user_id BINARY(16) DEFAULT NULL, updated_by_user_id BINARY(16) DEFAULT NULL, workspace_id BINARY(16) NOT NULL, INDEX payment_workspace_received_idx (workspace_id, received_on), INDEX IDX_65D29B329395C3F3 (customer_id), INDEX IDX_65D29B327D182D95 (created_by_user_id), INDEX IDX_65D29B322793CC5E (updated_by_user_id), INDEX IDX_65D29B3282D40A1F (workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE payment_allocations ADD CONSTRAINT FK_366592244C3A3BB FOREIGN KEY (payment_id) REFERENCES payments (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE payment_allocations ADD CONSTRAINT FK_36659224C33F7837 FOREIGN KEY (document_id) REFERENCES business_documents (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE payment_allocations ADD CONSTRAINT FK_366592247D182D95 FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE payment_allocations ADD CONSTRAINT FK_366592242793CC5E FOREIGN KEY (updated_by_user_id) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE payment_allocations ADD CONSTRAINT FK_3665922482D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE payments ADD CONSTRAINT FK_65D29B329395C3F3 FOREIGN KEY (customer_id) REFERENCES customers (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE payments ADD CONSTRAINT FK_65D29B327D182D95 FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE payments ADD CONSTRAINT FK_65D29B322793CC5E FOREIGN KEY (updated_by_user_id) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE payments ADD CONSTRAINT FK_65D29B3282D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE business_documents ADD open_minor BIGINT DEFAULT NULL, ADD settled_on DATE DEFAULT NULL');
        // Backfill what ReceivableLedger would compute: no payments exist yet,
        // so only the gross, advance payments and correcting credit notes count.
        $this->addSql("UPDATE business_documents SET open_minor = IF(prepaid_at IS NULL, gross_minor, 0), settled_on = prepaid_at WHERE type = 'invoice' AND status = 'posted'");
        $this->addSql("UPDATE business_documents SET open_minor = IF(corrects_id IS NULL, -gross_minor, 0), settled_on = IF(corrects_id IS NULL, NULL, document_date) WHERE type = 'credit_note' AND status = 'posted'");
        $this->addSql("UPDATE business_documents d JOIN (SELECT corrects_id, SUM(gross_minor) AS total, MAX(document_date) AS last FROM business_documents WHERE type = 'credit_note' AND status = 'posted' AND corrects_id IS NOT NULL GROUP BY corrects_id) c ON c.corrects_id = d.id SET d.open_minor = d.gross_minor - c.total, d.settled_on = IF(d.gross_minor - c.total = 0, c.last, NULL) WHERE d.type = 'invoice' AND d.status = 'posted' AND d.prepaid_at IS NULL");
        $this->addSql("UPDATE business_documents SET settled_on = document_date WHERE type = 'invoice' AND status = 'posted' AND open_minor = 0 AND settled_on IS NULL");
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE payment_allocations DROP FOREIGN KEY FK_366592244C3A3BB');
        $this->addSql('ALTER TABLE payment_allocations DROP FOREIGN KEY FK_36659224C33F7837');
        $this->addSql('ALTER TABLE payment_allocations DROP FOREIGN KEY FK_366592247D182D95');
        $this->addSql('ALTER TABLE payment_allocations DROP FOREIGN KEY FK_366592242793CC5E');
        $this->addSql('ALTER TABLE payment_allocations DROP FOREIGN KEY FK_3665922482D40A1F');
        $this->addSql('ALTER TABLE payments DROP FOREIGN KEY FK_65D29B329395C3F3');
        $this->addSql('ALTER TABLE payments DROP FOREIGN KEY FK_65D29B327D182D95');
        $this->addSql('ALTER TABLE payments DROP FOREIGN KEY FK_65D29B322793CC5E');
        $this->addSql('ALTER TABLE payments DROP FOREIGN KEY FK_65D29B3282D40A1F');
        $this->addSql('DROP TABLE payment_allocations');
        $this->addSql('DROP TABLE payments');
        $this->addSql('ALTER TABLE business_documents DROP open_minor, DROP settled_on');
    }
}
