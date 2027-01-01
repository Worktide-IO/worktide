<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'ERP E3: hourly_rates, billing_runs; invoice links on time entries, lines and documents';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE billing_runs (period_from DATE NOT NULL, period_to DATE NOT NULL, options JSON NOT NULL, document_count INT NOT NULL, time_entry_count INT NOT NULL, subscription_line_count INT NOT NULL, rolled_back_at DATETIME DEFAULT NULL, id BINARY(16) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, rolled_back_by_id BINARY(16) DEFAULT NULL, created_by_user_id BINARY(16) DEFAULT NULL, updated_by_user_id BINARY(16) DEFAULT NULL, workspace_id BINARY(16) NOT NULL, INDEX billing_run_workspace_idx (workspace_id, created_at), INDEX IDX_FF4845D8642333B9 (rolled_back_by_id), INDEX IDX_FF4845D87D182D95 (created_by_user_id), INDEX IDX_FF4845D82793CC5E (updated_by_user_id), INDEX IDX_FF4845D882D40A1F (workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE hourly_rates (rate_minor INT NOT NULL, currency VARCHAR(3) NOT NULL, valid_from DATE DEFAULT NULL, note VARCHAR(255) DEFAULT NULL, id BINARY(16) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, customer_id BINARY(16) DEFAULT NULL, project_id BINARY(16) DEFAULT NULL, user_id BINARY(16) DEFAULT NULL, type_of_work_id BINARY(16) DEFAULT NULL, created_by_user_id BINARY(16) DEFAULT NULL, updated_by_user_id BINARY(16) DEFAULT NULL, workspace_id BINARY(16) NOT NULL, INDEX hourly_rate_workspace_idx (workspace_id), INDEX IDX_D908DDE79395C3F3 (customer_id), INDEX IDX_D908DDE7166D1F9C (project_id), INDEX IDX_D908DDE7A76ED395 (user_id), INDEX IDX_D908DDE75B42744F (type_of_work_id), INDEX IDX_D908DDE77D182D95 (created_by_user_id), INDEX IDX_D908DDE72793CC5E (updated_by_user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE billing_runs ADD CONSTRAINT FK_FF4845D8642333B9 FOREIGN KEY (rolled_back_by_id) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE billing_runs ADD CONSTRAINT FK_FF4845D87D182D95 FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE billing_runs ADD CONSTRAINT FK_FF4845D82793CC5E FOREIGN KEY (updated_by_user_id) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE billing_runs ADD CONSTRAINT FK_FF4845D882D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE hourly_rates ADD CONSTRAINT FK_D908DDE79395C3F3 FOREIGN KEY (customer_id) REFERENCES customers (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE hourly_rates ADD CONSTRAINT FK_D908DDE7166D1F9C FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE hourly_rates ADD CONSTRAINT FK_D908DDE7A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE hourly_rates ADD CONSTRAINT FK_D908DDE75B42744F FOREIGN KEY (type_of_work_id) REFERENCES types_of_work (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE hourly_rates ADD CONSTRAINT FK_D908DDE77D182D95 FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE hourly_rates ADD CONSTRAINT FK_D908DDE72793CC5E FOREIGN KEY (updated_by_user_id) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE hourly_rates ADD CONSTRAINT FK_D908DDE782D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE business_document_lines ADD period_start DATE DEFAULT NULL, ADD period_end DATE DEFAULT NULL, ADD service_assignment_id BINARY(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE business_document_lines ADD CONSTRAINT FK_AC9718C212CB87A FOREIGN KEY (service_assignment_id) REFERENCES service_assignments (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_AC9718C212CB87A ON business_document_lines (service_assignment_id)');
        $this->addSql('ALTER TABLE business_documents ADD service_period_start DATE DEFAULT NULL, ADD billing_run_id BINARY(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE business_documents ADD CONSTRAINT FK_BBD474F7C139DD94 FOREIGN KEY (billing_run_id) REFERENCES billing_runs (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_BBD474F7C139DD94 ON business_documents (billing_run_id)');
        $this->addSql('ALTER TABLE time_entries ADD invoice_line_id BINARY(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE time_entries ADD CONSTRAINT FK_797F12A3BFA24391 FOREIGN KEY (invoice_line_id) REFERENCES business_document_lines (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_797F12A3BFA24391 ON time_entries (invoice_line_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE business_document_lines DROP FOREIGN KEY FK_AC9718C212CB87A');
        $this->addSql('DROP INDEX IDX_AC9718C212CB87A ON business_document_lines');
        $this->addSql('ALTER TABLE business_document_lines DROP period_start, DROP period_end, DROP service_assignment_id');
        $this->addSql('ALTER TABLE business_documents DROP FOREIGN KEY FK_BBD474F7C139DD94');
        $this->addSql('DROP INDEX IDX_BBD474F7C139DD94 ON business_documents');
        $this->addSql('ALTER TABLE business_documents DROP service_period_start, DROP billing_run_id');
        $this->addSql('ALTER TABLE time_entries DROP FOREIGN KEY FK_797F12A3BFA24391');
        $this->addSql('DROP INDEX IDX_797F12A3BFA24391 ON time_entries');
        $this->addSql('ALTER TABLE time_entries DROP invoice_line_id');
        $this->addSql('ALTER TABLE billing_runs DROP FOREIGN KEY FK_FF4845D8642333B9');
        $this->addSql('ALTER TABLE billing_runs DROP FOREIGN KEY FK_FF4845D87D182D95');
        $this->addSql('ALTER TABLE billing_runs DROP FOREIGN KEY FK_FF4845D82793CC5E');
        $this->addSql('ALTER TABLE billing_runs DROP FOREIGN KEY FK_FF4845D882D40A1F');
        $this->addSql('ALTER TABLE hourly_rates DROP FOREIGN KEY FK_D908DDE79395C3F3');
        $this->addSql('ALTER TABLE hourly_rates DROP FOREIGN KEY FK_D908DDE7166D1F9C');
        $this->addSql('ALTER TABLE hourly_rates DROP FOREIGN KEY FK_D908DDE7A76ED395');
        $this->addSql('ALTER TABLE hourly_rates DROP FOREIGN KEY FK_D908DDE75B42744F');
        $this->addSql('ALTER TABLE hourly_rates DROP FOREIGN KEY FK_D908DDE77D182D95');
        $this->addSql('ALTER TABLE hourly_rates DROP FOREIGN KEY FK_D908DDE72793CC5E');
        $this->addSql('ALTER TABLE hourly_rates DROP FOREIGN KEY FK_D908DDE782D40A1F');
        $this->addSql('DROP TABLE billing_runs');
        $this->addSql('DROP TABLE hourly_rates');
    }
}
