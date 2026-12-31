<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Symfony\Component\Uid\Uuid;

/**
 * Key-account acquisition, part 1: configurable pipeline stages, contacts per
 * account, one next step per lead.
 *
 *  - lead_pipeline_stages: per-workspace stages; every existing workspace gets
 *    the same nine defaults as LeadPipelineStageProvisioner::DEFAULTS.
 *  - leads.stage (enum string) → leads.stage_id (FK). Old values are mapped:
 *    discovered→Offen, qualified→Recherche, contacted→Erstansprache,
 *    engaged→Im Dialog, won→Gewonnen, lost→Verloren, on_hold→Zurückgestellt.
 *  - lead_contacts, lead_activities.contact_id, next-step + last-contact
 *    columns on leads.
 *
 * Stage ids are UUIDv7 generated here in PHP (not MySQL's v1 UUID()) so they
 * match every other id and any UUID_V7 route requirement.
 */
final class Version20261231000519 extends AbstractMigration
{
    /** Keep in sync with LeadPipelineStageProvisioner::DEFAULTS (a migration must not depend on app code). */
    private const STAGES = [
        // name, description, criterion, colour, outcome, isDefault, legacy enum value
        ['Offen', 'noch nicht bearbeitet', null, '#64748b', 'progress', 1, 'discovered'],
        ['Recherche', 'Person und Aufhänger klären', 'Das Account ist zur Bearbeitung übernommen; die Recherche nach Ansprechpartnern läuft.', '#7c3aed', 'progress', 0, 'qualified'],
        ['Erstansprache', 'angeschrieben, Antwort offen', 'Mindestens eine Person ist mit individuellem Aufhänger angesprochen.', '#2563eb', 'progress', 0, 'contacted'],
        ['Im Dialog', 'Antwort erhalten', 'Eine Person hat geantwortet oder zurückgerufen.', '#0f766e', 'progress', 0, 'engaged'],
        ['Termin', 'Gespräch vereinbart', 'Ein Gesprächstermin ist mit Datum bestätigt.', '#ca8a04', 'progress', 0, null],
        ['Angebot', 'Konditionen liegen vor', 'Ein Angebot oder Konditionen sind übermittelt.', '#ea580c', 'progress', 0, null],
        ['Gewonnen', 'Rahmenvereinbarung', 'Eine Vereinbarung ist unterschrieben oder der erste Auftrag ist da.', '#16a34a', 'won', 0, 'won'],
        ['Verloren', 'kein Interesse', 'Das Account hat abgesagt oder passt nicht.', '#dc2626', 'lost', 0, 'lost'],
        ['Zurückgestellt', 'später wieder aufnehmen', 'Bewusst geparkt, z. B. weil gerade kein Bedarf besteht.', '#94a3b8', 'parked', 0, 'on_hold'],
    ];

    public function getDescription(): string
    {
        return 'Lead pipeline stages per workspace, lead contacts, next step per lead.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE lead_pipeline_stages (name VARCHAR(60) NOT NULL, description VARCHAR(120) DEFAULT NULL, criterion LONGTEXT DEFAULT NULL, color VARCHAR(16) NOT NULL, position INT NOT NULL, outcome VARCHAR(16) NOT NULL, is_default TINYINT DEFAULT 0 NOT NULL, id BINARY(16) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, workspace_id BINARY(16) NOT NULL, INDEX IDX_F69FA0BF82D40A1F (workspace_id), INDEX lead_stage_workspace_position_idx (workspace_id, position), UNIQUE INDEX lead_stage_workspace_name_unique (workspace_id, name), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE lead_pipeline_stages ADD CONSTRAINT FK_F69FA0BF82D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');

        $this->addSql('CREATE TABLE lead_contacts (name VARCHAR(160) NOT NULL, job_title VARCHAR(160) DEFAULT NULL, buying_role VARCHAR(20) DEFAULT NULL, email VARCHAR(255) DEFAULT NULL, phone VARCHAR(64) DEFAULT NULL, linkedin_url VARCHAR(500) DEFAULT NULL, hook LONGTEXT DEFAULT NULL, preferred_channel VARCHAR(16) DEFAULT NULL, last_contacted_at DATETIME DEFAULT NULL, notes LONGTEXT DEFAULT NULL, position INT DEFAULT 0 NOT NULL, id BINARY(16) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, lead_id BINARY(16) NOT NULL, stage_id BINARY(16) DEFAULT NULL, workspace_id BINARY(16) NOT NULL, INDEX IDX_991397702298D193 (stage_id), INDEX IDX_9913977082D40A1F (workspace_id), INDEX lead_contact_lead_idx (lead_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE lead_contacts ADD CONSTRAINT FK_9913977055458D FOREIGN KEY (lead_id) REFERENCES leads (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE lead_contacts ADD CONSTRAINT FK_991397702298D193 FOREIGN KEY (stage_id) REFERENCES lead_pipeline_stages (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE lead_contacts ADD CONSTRAINT FK_9913977082D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');

        $this->addSql('ALTER TABLE lead_activities ADD contact_id BINARY(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE lead_activities ADD CONSTRAINT FK_9D6AB479E7A1254A FOREIGN KEY (contact_id) REFERENCES lead_contacts (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_9D6AB479E7A1254A ON lead_activities (contact_id)');

        // New lead columns; stage_id nullable until the data is mapped.
        $this->addSql('ALTER TABLE leads ADD stage_id BINARY(16) DEFAULT NULL, ADD stage_entered_at DATETIME DEFAULT NULL, ADD potential VARCHAR(8) DEFAULT NULL, ADD next_step VARCHAR(255) DEFAULT NULL, ADD next_step_due_on DATE DEFAULT NULL, ADD next_step_assignee_id BINARY(16) DEFAULT NULL, ADD last_contacted_at DATETIME DEFAULT NULL, ADD last_contact_type VARCHAR(16) DEFAULT NULL');

        // Seed the default stages for every existing workspace and map its leads.
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        foreach ($this->connection->fetchFirstColumn('SELECT id FROM workspaces') as $workspaceId) {
            foreach (self::STAGES as $position => [$name, $description, $criterion, $color, $outcome, $isDefault, $legacy]) {
                $stageId = Uuid::v7()->toBinary();
                $this->addSql(
                    'INSERT INTO lead_pipeline_stages (id, workspace_id, name, description, criterion, color, position, outcome, is_default, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [$stageId, $workspaceId, $name, $description, $criterion, $color, $position, $outcome, $isDefault, $now, $now],
                    [ParameterType::BINARY, ParameterType::BINARY],
                );
                if ($legacy !== null) {
                    $this->addSql(
                        'UPDATE leads SET stage_id = ?, stage_entered_at = updated_at WHERE workspace_id = ? AND stage = ?',
                        [$stageId, $workspaceId, $legacy],
                        [ParameterType::BINARY, ParameterType::BINARY],
                    );
                }
            }
        }

        $this->addSql('DROP INDEX lead_workspace_stage_idx ON leads');
        $this->addSql('ALTER TABLE leads MODIFY stage_id BINARY(16) NOT NULL, DROP stage');
        $this->addSql('ALTER TABLE leads ADD CONSTRAINT FK_179045522298D193 FOREIGN KEY (stage_id) REFERENCES lead_pipeline_stages (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE leads ADD CONSTRAINT FK_179045527ED69DA4 FOREIGN KEY (next_step_assignee_id) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_179045522298D193 ON leads (stage_id)');
        $this->addSql('CREATE INDEX IDX_179045527ED69DA4 ON leads (next_step_assignee_id)');
        $this->addSql('CREATE INDEX lead_next_step_due_idx ON leads (workspace_id, next_step_due_on)');
        $this->addSql('CREATE INDEX lead_workspace_stage_idx ON leads (workspace_id, stage_id)');
    }

    public function down(Schema $schema): void
    {
        // Map back onto the legacy enum via the stage outcome/name; custom stages fall back to 'discovered'.
        $this->addSql('ALTER TABLE leads ADD stage VARCHAR(16) NOT NULL DEFAULT \'discovered\'');
        $this->addSql("UPDATE leads l JOIN lead_pipeline_stages s ON s.id = l.stage_id SET l.stage = CASE
            WHEN s.outcome = 'won' THEN 'won'
            WHEN s.outcome = 'lost' THEN 'lost'
            WHEN s.outcome = 'parked' THEN 'on_hold'
            WHEN s.name = 'Recherche' THEN 'qualified'
            WHEN s.name = 'Erstansprache' THEN 'contacted'
            WHEN s.name IN ('Im Dialog', 'Termin', 'Angebot') THEN 'engaged'
            ELSE 'discovered' END");

        $this->addSql('ALTER TABLE leads DROP FOREIGN KEY FK_179045522298D193');
        $this->addSql('ALTER TABLE leads DROP FOREIGN KEY FK_179045527ED69DA4');
        $this->addSql('DROP INDEX IDX_179045522298D193 ON leads');
        $this->addSql('DROP INDEX IDX_179045527ED69DA4 ON leads');
        $this->addSql('DROP INDEX lead_workspace_stage_idx ON leads');
        $this->addSql('DROP INDEX lead_next_step_due_idx ON leads');
        $this->addSql('ALTER TABLE leads DROP stage_id, DROP stage_entered_at, DROP potential, DROP next_step, DROP next_step_due_on, DROP next_step_assignee_id, DROP last_contacted_at, DROP last_contact_type, ALTER stage DROP DEFAULT');
        $this->addSql('CREATE INDEX lead_workspace_stage_idx ON leads (workspace_id, stage)');

        $this->addSql('ALTER TABLE lead_activities DROP FOREIGN KEY FK_9D6AB479E7A1254A');
        $this->addSql('DROP INDEX IDX_9D6AB479E7A1254A ON lead_activities');
        $this->addSql('ALTER TABLE lead_activities DROP contact_id');

        $this->addSql('DROP TABLE lead_contacts');
        $this->addSql('DROP TABLE lead_pipeline_stages');
    }
}
