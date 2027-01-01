<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20270101150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'E0d-2: product attribute set, value history';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE product_value_history (id BIGINT UNSIGNED AUTO_INCREMENT NOT NULL, attribute_code VARCHAR(64) NOT NULL, channel VARCHAR(64) DEFAULT \'\' NOT NULL, locale VARCHAR(12) DEFAULT \'\' NOT NULL, old_value LONGTEXT DEFAULT NULL, new_value LONGTEXT DEFAULT NULL, created_at DATETIME NOT NULL, workspace_id BINARY(16) NOT NULL, product_id BINARY(16) NOT NULL, attribute_id BINARY(16) DEFAULT NULL, user_id BINARY(16) DEFAULT NULL, INDEX product_value_history_product_idx (product_id, created_at), INDEX IDX_16F519D982D40A1F (workspace_id), INDEX IDX_16F519D94584665A (product_id), INDEX IDX_16F519D9B6E62EFA (attribute_id), INDEX IDX_16F519D9A76ED395 (user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE product_value_history ADD CONSTRAINT FK_16F519D982D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE product_value_history ADD CONSTRAINT FK_16F519D94584665A FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE product_value_history ADD CONSTRAINT FK_16F519D9B6E62EFA FOREIGN KEY (attribute_id) REFERENCES product_attributes (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE product_value_history ADD CONSTRAINT FK_16F519D9A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE products ADD attribute_set_id BINARY(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE products ADD CONSTRAINT FK_B3BA5A5A321A2342 FOREIGN KEY (attribute_set_id) REFERENCES product_attribute_sets (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_B3BA5A5A321A2342 ON products (attribute_set_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE product_value_history DROP FOREIGN KEY FK_16F519D982D40A1F');
        $this->addSql('ALTER TABLE product_value_history DROP FOREIGN KEY FK_16F519D94584665A');
        $this->addSql('ALTER TABLE product_value_history DROP FOREIGN KEY FK_16F519D9B6E62EFA');
        $this->addSql('ALTER TABLE product_value_history DROP FOREIGN KEY FK_16F519D9A76ED395');
        $this->addSql('DROP TABLE product_value_history');
        $this->addSql('ALTER TABLE products DROP FOREIGN KEY FK_B3BA5A5A321A2342');
        $this->addSql('DROP INDEX IDX_B3BA5A5A321A2342 ON products');
        $this->addSql('ALTER TABLE products DROP attribute_set_id');
    }
}
