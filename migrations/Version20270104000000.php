<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use App\Erp\DunningLevelTemplates;
use Doctrine\Migrations\AbstractMigration;
use Symfony\Component\Uid\Uuid;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20270104000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'E4c: dunning levels, invoice dunning state, dunning notice snapshot';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE dunning_levels (level SMALLINT NOT NULL, name VARCHAR(80) NOT NULL, days_after SMALLINT NOT NULL, fee_minor INT DEFAULT 0 NOT NULL, payment_days SMALLINT NOT NULL, intro_text LONGTEXT NOT NULL, active TINYINT DEFAULT 1 NOT NULL, id BINARY(16) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, workspace_id BINARY(16) NOT NULL, UNIQUE INDEX dunning_level_workspace_level_uniq (workspace_id, level), INDEX IDX_B8D8348082D40A1F (workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE dunning_levels ADD CONSTRAINT FK_B8D8348082D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE business_documents ADD dunned_level SMALLINT DEFAULT 0 NOT NULL, ADD dunned_on DATE DEFAULT NULL, ADD dunning_snapshot JSON DEFAULT NULL');

        // Workspaces that switched payments on before E4c get the default levels the provisioner now creates.
        $now = date('Y-m-d H:i:s');
        foreach ($this->connection->fetchFirstColumn("SELECT DISTINCT workspace_id FROM workspace_modules WHERE code = 'payments'") as $workspace) {
            foreach (DunningLevelTemplates::all() as $t) {
                $this->addSql(
                    'INSERT INTO dunning_levels (id, workspace_id, level, name, days_after, fee_minor, payment_days, intro_text, active, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)',
                    [Uuid::v7()->toBinary(), $workspace, $t['level'], $t['name'], $t['daysAfter'], $t['feeMinor'], $t['paymentDays'], $t['introText'], $now, $now],
                );
            }
        }
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE dunning_levels DROP FOREIGN KEY FK_B8D8348082D40A1F');
        $this->addSql('DROP TABLE dunning_levels');
        $this->addSql('ALTER TABLE business_documents DROP dunned_level, DROP dunned_on, DROP dunning_snapshot');
    }
}
