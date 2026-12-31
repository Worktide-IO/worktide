<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * ERP E0a: per-workspace module switches (docs/erp-plan.md, section 2.1).
 * No row = module off, so existing workspaces start with everything off.
 */
final class Version20270101100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'ERP: workspace_modules (per-workspace module switches)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE workspace_modules (code VARCHAR(32) NOT NULL, enabled TINYINT NOT NULL, enabled_at DATETIME DEFAULT NULL, id BINARY(16) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, enabled_by_user_id BINARY(16) DEFAULT NULL, workspace_id BINARY(16) NOT NULL, INDEX IDX_F68AA8DC618A6498 (enabled_by_user_id), INDEX IDX_F68AA8DC82D40A1F (workspace_id), UNIQUE INDEX workspace_module_code_uniq (workspace_id, code), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE workspace_modules ADD CONSTRAINT FK_F68AA8DC618A6498 FOREIGN KEY (enabled_by_user_id) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE workspace_modules ADD CONSTRAINT FK_F68AA8DC82D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE workspace_modules');
    }
}
