<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Erp\PaymentTermTemplates;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Symfony\Component\Uid\Uuid;

/**
 * Payment terms, partner addresses and the commercial partner fields.
 *
 * Templates are normally created when sales or purchasing is switched on
 * ({@see \App\EventSubscriber\ErpDefaultsProvisioner}). Workspaces that had
 * one of them on before this migration never pass that moment again, so the
 * migration gives them the templates once.
 */
final class Version20270101130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'ERP E0c: payment terms, partner addresses, creditor number, tax number and currency on customers';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE partner_addresses (type VARCHAR(16) NOT NULL, label VARCHAR(80) DEFAULT NULL, recipient VARCHAR(200) DEFAULT NULL, attention VARCHAR(120) DEFAULT NULL, address_line1 VARCHAR(200) NOT NULL, address_line2 VARCHAR(200) DEFAULT NULL, zip VARCHAR(20) NOT NULL, city VARCHAR(120) NOT NULL, country VARCHAR(2) NOT NULL, preferred TINYINT NOT NULL, id BINARY(16) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, customer_id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, INDEX partner_address_customer_idx (customer_id, type), INDEX IDX_441DEE029395C3F3 (customer_id), INDEX IDX_441DEE0282D40A1F (workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE payment_terms (code VARCHAR(32) NOT NULL, name VARCHAR(120) NOT NULL, net_days SMALLINT NOT NULL, discount_percent NUMERIC(5, 2) DEFAULT NULL, discount_days SMALLINT DEFAULT NULL, print_text VARCHAR(500) DEFAULT NULL, active TINYINT NOT NULL, position INT NOT NULL, id BINARY(16) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, workspace_id BINARY(16) NOT NULL, UNIQUE INDEX payment_term_workspace_code_uniq (workspace_id, code), INDEX IDX_DFEB09C382D40A1F (workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE partner_addresses ADD CONSTRAINT FK_441DEE029395C3F3 FOREIGN KEY (customer_id) REFERENCES customers (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE partner_addresses ADD CONSTRAINT FK_441DEE0282D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE payment_terms ADD CONSTRAINT FK_DFEB09C382D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE customers ADD supplier_number VARCHAR(40) DEFAULT NULL, ADD tax_number VARCHAR(40) DEFAULT NULL, ADD default_currency VARCHAR(3) DEFAULT NULL, ADD payment_term_id BINARY(16) DEFAULT NULL, ADD supplier_payment_term_id BINARY(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE customers ADD CONSTRAINT FK_62534E2117653B16 FOREIGN KEY (payment_term_id) REFERENCES payment_terms (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE customers ADD CONSTRAINT FK_62534E217E66EB62 FOREIGN KEY (supplier_payment_term_id) REFERENCES payment_terms (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_62534E2117653B16 ON customers (payment_term_id)');
        $this->addSql('CREATE INDEX IDX_62534E217E66EB62 ON customers (supplier_payment_term_id)');

        $workspaces = $this->connection->fetchFirstColumn(
            "SELECT DISTINCT workspace_id FROM workspace_modules WHERE enabled = 1 AND code IN ('sales', 'purchasing')",
        );
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        foreach ($workspaces as $workspaceId) {
            foreach (PaymentTermTemplates::all() as $position => $term) {
                $this->addSql(
                    'INSERT INTO payment_terms (id, workspace_id, code, name, net_days, discount_percent, discount_days, print_text, active, position, created_at, updated_at)'
                    . ' VALUES (?, ?, ?, ?, ?, ?, ?, NULL, 1, ?, ?, ?)',
                    [Uuid::v7()->toBinary(), $workspaceId, $term['code'], $term['name'], $term['netDays'], $term['discountPercent'], $term['discountDays'], $position, $now, $now],
                );
            }
        }
    }

    public function down(Schema $schema): void
    {
        // customers points at payment_terms: drop its keys and columns first.
        $this->addSql('ALTER TABLE customers DROP FOREIGN KEY FK_62534E2117653B16');
        $this->addSql('ALTER TABLE customers DROP FOREIGN KEY FK_62534E217E66EB62');
        $this->addSql('DROP INDEX IDX_62534E2117653B16 ON customers');
        $this->addSql('DROP INDEX IDX_62534E217E66EB62 ON customers');
        $this->addSql('ALTER TABLE customers DROP supplier_number, DROP tax_number, DROP default_currency, DROP payment_term_id, DROP supplier_payment_term_id');
        $this->addSql('ALTER TABLE partner_addresses DROP FOREIGN KEY FK_441DEE029395C3F3');
        $this->addSql('ALTER TABLE partner_addresses DROP FOREIGN KEY FK_441DEE0282D40A1F');
        $this->addSql('ALTER TABLE payment_terms DROP FOREIGN KEY FK_DFEB09C382D40A1F');
        $this->addSql('DROP TABLE partner_addresses');
        $this->addSql('DROP TABLE payment_terms');
    }
}
