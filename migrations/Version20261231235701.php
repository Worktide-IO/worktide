<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261231235701 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Align schema with the ORM mapping: drop stale DC2Type comments on channels, use Doctrine index names on project_share(s|_invitations)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE channels CHANGE sync_started_at sync_started_at DATETIME DEFAULT NULL, CHANGE revenue_synced_at revenue_synced_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE project_share_invitations RENAME INDEX idx_psi_accepted_by TO IDX_6517CE2C20F699D9');
        $this->addSql('ALTER TABLE project_share_invitations RENAME INDEX idx_psi_created_by TO IDX_6517CE2C7D182D95');
        $this->addSql('ALTER TABLE project_share_invitations RENAME INDEX idx_psi_updated_by TO IDX_6517CE2C2793CC5E');
        $this->addSql('ALTER TABLE project_shares RENAME INDEX idx_ps_accepted_by TO IDX_87FB9A3620F699D9');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE channels CHANGE sync_started_at sync_started_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', CHANGE revenue_synced_at revenue_synced_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\'');
        $this->addSql('ALTER TABLE project_share_invitations RENAME INDEX idx_6517ce2c20f699d9 TO IDX_PSI_accepted_by');
        $this->addSql('ALTER TABLE project_share_invitations RENAME INDEX idx_6517ce2c7d182d95 TO IDX_PSI_created_by');
        $this->addSql('ALTER TABLE project_share_invitations RENAME INDEX idx_6517ce2c2793cc5e TO IDX_PSI_updated_by');
        $this->addSql('ALTER TABLE project_shares RENAME INDEX idx_87fb9a3620f699d9 TO IDX_PS_accepted_by');
    }
}
