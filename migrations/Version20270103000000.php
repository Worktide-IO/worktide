<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** E4b: bank statements (camt import) and their transactions. */
final class Version20270103000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Bank statements and transactions (camt import, E4b)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE bank_statements (format VARCHAR(10) NOT NULL, message_id VARCHAR(35) DEFAULT NULL, account_iban VARCHAR(34) DEFAULT NULL, currency VARCHAR(3) DEFAULT NULL, from_date DATE DEFAULT NULL, to_date DATE DEFAULT NULL, file_name VARCHAR(255) NOT NULL, file_sha256 VARCHAR(64) NOT NULL, position SMALLINT NOT NULL, transaction_count INT DEFAULT 0 NOT NULL, duplicate_count INT DEFAULT 0 NOT NULL, id BINARY(16) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, created_by_user_id BINARY(16) DEFAULT NULL, updated_by_user_id BINARY(16) DEFAULT NULL, workspace_id BINARY(16) NOT NULL, UNIQUE INDEX bank_statement_file_uniq (workspace_id, file_sha256, position), INDEX IDX_2B0806E57D182D95 (created_by_user_id), INDEX IDX_2B0806E52793CC5E (updated_by_user_id), INDEX IDX_2B0806E582D40A1F (workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE bank_transactions (booking_date DATE NOT NULL, value_date DATE DEFAULT NULL, amount_minor BIGINT NOT NULL, currency VARCHAR(3) NOT NULL, counterparty_name VARCHAR(140) DEFAULT NULL, counterparty_iban VARCHAR(34) DEFAULT NULL, remittance LONGTEXT DEFAULT NULL, reference VARCHAR(35) DEFAULT NULL, end_to_end_id VARCHAR(35) DEFAULT NULL, fingerprint VARCHAR(64) NOT NULL, ignored TINYINT DEFAULT 0 NOT NULL, id BINARY(16) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, statement_id BINARY(16) NOT NULL, payment_id BINARY(16) DEFAULT NULL, workspace_id BINARY(16) NOT NULL, INDEX bank_transaction_workspace_booking_idx (workspace_id, booking_date), UNIQUE INDEX bank_transaction_fingerprint_uniq (workspace_id, fingerprint), INDEX IDX_2A30FD57849CB65B (statement_id), INDEX IDX_2A30FD574C3A3BB (payment_id), INDEX IDX_2A30FD5782D40A1F (workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE bank_statements ADD CONSTRAINT FK_2B0806E57D182D95 FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE bank_statements ADD CONSTRAINT FK_2B0806E52793CC5E FOREIGN KEY (updated_by_user_id) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE bank_statements ADD CONSTRAINT FK_2B0806E582D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE bank_transactions ADD CONSTRAINT FK_2A30FD57849CB65B FOREIGN KEY (statement_id) REFERENCES bank_statements (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE bank_transactions ADD CONSTRAINT FK_2A30FD574C3A3BB FOREIGN KEY (payment_id) REFERENCES payments (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE bank_transactions ADD CONSTRAINT FK_2A30FD5782D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE bank_statements DROP FOREIGN KEY FK_2B0806E57D182D95');
        $this->addSql('ALTER TABLE bank_statements DROP FOREIGN KEY FK_2B0806E52793CC5E');
        $this->addSql('ALTER TABLE bank_statements DROP FOREIGN KEY FK_2B0806E582D40A1F');
        $this->addSql('ALTER TABLE bank_transactions DROP FOREIGN KEY FK_2A30FD57849CB65B');
        $this->addSql('ALTER TABLE bank_transactions DROP FOREIGN KEY FK_2A30FD574C3A3BB');
        $this->addSql('ALTER TABLE bank_transactions DROP FOREIGN KEY FK_2A30FD5782D40A1F');
        $this->addSql('DROP TABLE bank_statements');
        $this->addSql('DROP TABLE bank_transactions');
    }
}
