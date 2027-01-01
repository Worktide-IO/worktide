<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20270105000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'E4d: accounting export settings, exports, exported marks';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE accounting_export_settings (consultant_number INT DEFAULT NULL, client_number INT DEFAULT NULL, chart VARCHAR(8) NOT NULL, account_length SMALLINT NOT NULL, fiscal_year_start_month SMALLINT NOT NULL, bank_account VARCHAR(9) NOT NULL, cash_account VARCHAR(9) NOT NULL, collective_debtor VARCHAR(9) NOT NULL, debtor_from_customer_number TINYINT DEFAULT 1 NOT NULL, lock_bookings TINYINT DEFAULT 1 NOT NULL, revenue_accounts JSON NOT NULL, id BINARY(16) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, workspace_id BINARY(16) NOT NULL, UNIQUE INDEX accounting_export_settings_workspace_uniq (workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE accounting_exports (format VARCHAR(16) NOT NULL, period_from DATE NOT NULL, period_to DATE NOT NULL, document_count INT DEFAULT 0 NOT NULL, payment_count INT DEFAULT 0 NOT NULL, row_count INT DEFAULT 0 NOT NULL, file_name VARCHAR(120) NOT NULL, file_path VARCHAR(255) NOT NULL, file_sha256 VARCHAR(64) NOT NULL, items JSON NOT NULL, id BINARY(16) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, created_by_user_id BINARY(16) DEFAULT NULL, updated_by_user_id BINARY(16) DEFAULT NULL, workspace_id BINARY(16) NOT NULL, INDEX IDX_D5A6E9777D182D95 (created_by_user_id), INDEX IDX_D5A6E9772793CC5E (updated_by_user_id), INDEX IDX_D5A6E97782D40A1F (workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE accounting_export_settings ADD CONSTRAINT FK_3F7DA8E582D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE accounting_exports ADD CONSTRAINT FK_D5A6E9777D182D95 FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE accounting_exports ADD CONSTRAINT FK_D5A6E9772793CC5E FOREIGN KEY (updated_by_user_id) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE accounting_exports ADD CONSTRAINT FK_D5A6E97782D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE business_documents ADD exported_at DATETIME DEFAULT NULL, ADD exported_cancellation_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE payments ADD exported_at DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE accounting_export_settings DROP FOREIGN KEY FK_3F7DA8E582D40A1F');
        $this->addSql('ALTER TABLE accounting_exports DROP FOREIGN KEY FK_D5A6E9777D182D95');
        $this->addSql('ALTER TABLE accounting_exports DROP FOREIGN KEY FK_D5A6E9772793CC5E');
        $this->addSql('ALTER TABLE accounting_exports DROP FOREIGN KEY FK_D5A6E97782D40A1F');
        $this->addSql('DROP TABLE accounting_export_settings');
        $this->addSql('DROP TABLE accounting_exports');
        $this->addSql('ALTER TABLE business_documents DROP exported_at, DROP exported_cancellation_at');
        $this->addSql('ALTER TABLE payments DROP exported_at');
    }
}
