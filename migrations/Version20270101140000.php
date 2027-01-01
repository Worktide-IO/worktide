<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20270101140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'ERP E0d: product attributes, options, attribute sets and groups, typed value tables';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE product_attribute_group_items (position INT NOT NULL, id BINARY(16) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, group_id BINARY(16) NOT NULL, attribute_set_id BINARY(16) NOT NULL, attribute_id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, INDEX product_attribute_group_item_group_idx (group_id, position), UNIQUE INDEX product_attribute_set_attribute_uniq (attribute_set_id, attribute_id), INDEX IDX_F841BBD3FE54D947 (group_id), INDEX IDX_F841BBD3321A2342 (attribute_set_id), INDEX IDX_F841BBD3B6E62EFA (attribute_id), INDEX IDX_F841BBD382D40A1F (workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE product_attribute_groups (name VARCHAR(120) NOT NULL, name_translations JSON NOT NULL, position INT NOT NULL, id BINARY(16) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, attribute_set_id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, INDEX product_attribute_group_set_idx (attribute_set_id, position), INDEX IDX_5C0073D6321A2342 (attribute_set_id), INDEX IDX_5C0073D682D40A1F (workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE product_attribute_options (name VARCHAR(120) NOT NULL, name_translations JSON NOT NULL, swatch VARCHAR(7) DEFAULT NULL, position INT NOT NULL, is_archived TINYINT NOT NULL, id BINARY(16) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, attribute_id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, INDEX product_attribute_option_attr_idx (attribute_id, position), INDEX IDX_EF2C9110B6E62EFA (attribute_id), INDEX IDX_EF2C911082D40A1F (workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE product_attribute_sets (name VARCHAR(120) NOT NULL, position INT NOT NULL, id BINARY(16) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, workspace_id BINARY(16) NOT NULL, INDEX IDX_9C0C9F7582D40A1F (workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE product_attributes (code VARCHAR(64) NOT NULL, name VARCHAR(120) NOT NULL, name_translations JSON NOT NULL, input_type VARCHAR(16) NOT NULL, unit VARCHAR(16) DEFAULT NULL, is_required TINYINT NOT NULL, is_translatable TINYINT NOT NULL, is_channel_scoped TINYINT NOT NULL, is_filterable TINYINT NOT NULL, is_searchable TINYINT NOT NULL, is_sortable TINYINT NOT NULL, is_comparable TINYINT NOT NULL, is_variant_axis TINYINT NOT NULL, is_archived TINYINT NOT NULL, archived_at DATETIME DEFAULT NULL, position INT NOT NULL, id BINARY(16) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, workspace_id BINARY(16) NOT NULL, UNIQUE INDEX product_attribute_workspace_code_uniq (workspace_id, code), INDEX IDX_A2FCC15B82D40A1F (workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE product_values_datetime (id BIGINT UNSIGNED AUTO_INCREMENT NOT NULL, channel VARCHAR(64) DEFAULT \'\' NOT NULL, locale VARCHAR(12) DEFAULT \'\' NOT NULL, value DATETIME DEFAULT NULL, workspace_id BINARY(16) NOT NULL, product_id BINARY(16) NOT NULL, attribute_id BINARY(16) NOT NULL, INDEX product_values_datetime_attr_value_idx (attribute_id, value), UNIQUE INDEX product_values_datetime_uniq (product_id, attribute_id, channel, locale), INDEX IDX_9F4B60DF82D40A1F (workspace_id), INDEX IDX_9F4B60DF4584665A (product_id), INDEX IDX_9F4B60DFB6E62EFA (attribute_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE product_values_decimal (id BIGINT UNSIGNED AUTO_INCREMENT NOT NULL, channel VARCHAR(64) DEFAULT \'\' NOT NULL, locale VARCHAR(12) DEFAULT \'\' NOT NULL, value NUMERIC(20, 6) DEFAULT NULL, workspace_id BINARY(16) NOT NULL, product_id BINARY(16) NOT NULL, attribute_id BINARY(16) NOT NULL, INDEX product_values_decimal_attr_value_idx (attribute_id, value), UNIQUE INDEX product_values_decimal_uniq (product_id, attribute_id, channel, locale), INDEX IDX_54409E5882D40A1F (workspace_id), INDEX IDX_54409E584584665A (product_id), INDEX IDX_54409E58B6E62EFA (attribute_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE product_values_int (id BIGINT UNSIGNED AUTO_INCREMENT NOT NULL, channel VARCHAR(64) DEFAULT \'\' NOT NULL, locale VARCHAR(12) DEFAULT \'\' NOT NULL, value INT DEFAULT NULL, workspace_id BINARY(16) NOT NULL, product_id BINARY(16) NOT NULL, attribute_id BINARY(16) NOT NULL, INDEX product_values_int_attr_value_idx (attribute_id, value), UNIQUE INDEX product_values_int_uniq (product_id, attribute_id, channel, locale), INDEX IDX_678305BC82D40A1F (workspace_id), INDEX IDX_678305BC4584665A (product_id), INDEX IDX_678305BCB6E62EFA (attribute_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE product_values_option (id BIGINT UNSIGNED AUTO_INCREMENT NOT NULL, channel VARCHAR(64) DEFAULT \'\' NOT NULL, position INT DEFAULT 0 NOT NULL, workspace_id BINARY(16) NOT NULL, product_id BINARY(16) NOT NULL, attribute_id BINARY(16) NOT NULL, option_id BINARY(16) NOT NULL, INDEX product_values_option_attr_option_idx (attribute_id, option_id), UNIQUE INDEX product_values_option_uniq (product_id, attribute_id, channel, option_id), INDEX IDX_3C23F9B882D40A1F (workspace_id), INDEX IDX_3C23F9B84584665A (product_id), INDEX IDX_3C23F9B8B6E62EFA (attribute_id), INDEX IDX_3C23F9B8A7C41D6F (option_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE product_values_text (id BIGINT UNSIGNED AUTO_INCREMENT NOT NULL, channel VARCHAR(64) DEFAULT \'\' NOT NULL, locale VARCHAR(12) DEFAULT \'\' NOT NULL, value LONGTEXT DEFAULT NULL, workspace_id BINARY(16) NOT NULL, product_id BINARY(16) NOT NULL, attribute_id BINARY(16) NOT NULL, UNIQUE INDEX product_values_text_uniq (product_id, attribute_id, channel, locale), INDEX IDX_454909A582D40A1F (workspace_id), INDEX IDX_454909A54584665A (product_id), INDEX IDX_454909A5B6E62EFA (attribute_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE product_values_varchar (id BIGINT UNSIGNED AUTO_INCREMENT NOT NULL, channel VARCHAR(64) DEFAULT \'\' NOT NULL, locale VARCHAR(12) DEFAULT \'\' NOT NULL, value VARCHAR(255) DEFAULT NULL, workspace_id BINARY(16) NOT NULL, product_id BINARY(16) NOT NULL, attribute_id BINARY(16) NOT NULL, INDEX product_values_varchar_attr_value_idx (attribute_id, value(64)), UNIQUE INDEX product_values_varchar_uniq (product_id, attribute_id, channel, locale), INDEX IDX_F169F07782D40A1F (workspace_id), INDEX IDX_F169F0774584665A (product_id), INDEX IDX_F169F077B6E62EFA (attribute_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE product_attribute_group_items ADD CONSTRAINT FK_F841BBD3FE54D947 FOREIGN KEY (group_id) REFERENCES product_attribute_groups (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE product_attribute_group_items ADD CONSTRAINT FK_F841BBD3321A2342 FOREIGN KEY (attribute_set_id) REFERENCES product_attribute_sets (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE product_attribute_group_items ADD CONSTRAINT FK_F841BBD3B6E62EFA FOREIGN KEY (attribute_id) REFERENCES product_attributes (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE product_attribute_group_items ADD CONSTRAINT FK_F841BBD382D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE product_attribute_groups ADD CONSTRAINT FK_5C0073D6321A2342 FOREIGN KEY (attribute_set_id) REFERENCES product_attribute_sets (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE product_attribute_groups ADD CONSTRAINT FK_5C0073D682D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE product_attribute_options ADD CONSTRAINT FK_EF2C9110B6E62EFA FOREIGN KEY (attribute_id) REFERENCES product_attributes (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE product_attribute_options ADD CONSTRAINT FK_EF2C911082D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE product_attribute_sets ADD CONSTRAINT FK_9C0C9F7582D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE product_attributes ADD CONSTRAINT FK_A2FCC15B82D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE product_values_datetime ADD CONSTRAINT FK_9F4B60DF82D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE product_values_datetime ADD CONSTRAINT FK_9F4B60DF4584665A FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE product_values_datetime ADD CONSTRAINT FK_9F4B60DFB6E62EFA FOREIGN KEY (attribute_id) REFERENCES product_attributes (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE product_values_decimal ADD CONSTRAINT FK_54409E5882D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE product_values_decimal ADD CONSTRAINT FK_54409E584584665A FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE product_values_decimal ADD CONSTRAINT FK_54409E58B6E62EFA FOREIGN KEY (attribute_id) REFERENCES product_attributes (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE product_values_int ADD CONSTRAINT FK_678305BC82D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE product_values_int ADD CONSTRAINT FK_678305BC4584665A FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE product_values_int ADD CONSTRAINT FK_678305BCB6E62EFA FOREIGN KEY (attribute_id) REFERENCES product_attributes (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE product_values_option ADD CONSTRAINT FK_3C23F9B882D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE product_values_option ADD CONSTRAINT FK_3C23F9B84584665A FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE product_values_option ADD CONSTRAINT FK_3C23F9B8B6E62EFA FOREIGN KEY (attribute_id) REFERENCES product_attributes (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE product_values_option ADD CONSTRAINT FK_3C23F9B8A7C41D6F FOREIGN KEY (option_id) REFERENCES product_attribute_options (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE product_values_text ADD CONSTRAINT FK_454909A582D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE product_values_text ADD CONSTRAINT FK_454909A54584665A FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE product_values_text ADD CONSTRAINT FK_454909A5B6E62EFA FOREIGN KEY (attribute_id) REFERENCES product_attributes (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE product_values_varchar ADD CONSTRAINT FK_F169F07782D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE product_values_varchar ADD CONSTRAINT FK_F169F0774584665A FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE product_values_varchar ADD CONSTRAINT FK_F169F077B6E62EFA FOREIGN KEY (attribute_id) REFERENCES product_attributes (id) ON DELETE RESTRICT');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE product_attribute_group_items DROP FOREIGN KEY FK_F841BBD3FE54D947');
        $this->addSql('ALTER TABLE product_attribute_group_items DROP FOREIGN KEY FK_F841BBD3321A2342');
        $this->addSql('ALTER TABLE product_attribute_group_items DROP FOREIGN KEY FK_F841BBD3B6E62EFA');
        $this->addSql('ALTER TABLE product_attribute_group_items DROP FOREIGN KEY FK_F841BBD382D40A1F');
        $this->addSql('ALTER TABLE product_attribute_groups DROP FOREIGN KEY FK_5C0073D6321A2342');
        $this->addSql('ALTER TABLE product_attribute_groups DROP FOREIGN KEY FK_5C0073D682D40A1F');
        $this->addSql('ALTER TABLE product_attribute_options DROP FOREIGN KEY FK_EF2C9110B6E62EFA');
        $this->addSql('ALTER TABLE product_attribute_options DROP FOREIGN KEY FK_EF2C911082D40A1F');
        $this->addSql('ALTER TABLE product_attribute_sets DROP FOREIGN KEY FK_9C0C9F7582D40A1F');
        $this->addSql('ALTER TABLE product_attributes DROP FOREIGN KEY FK_A2FCC15B82D40A1F');
        $this->addSql('ALTER TABLE product_values_datetime DROP FOREIGN KEY FK_9F4B60DF82D40A1F');
        $this->addSql('ALTER TABLE product_values_datetime DROP FOREIGN KEY FK_9F4B60DF4584665A');
        $this->addSql('ALTER TABLE product_values_datetime DROP FOREIGN KEY FK_9F4B60DFB6E62EFA');
        $this->addSql('ALTER TABLE product_values_decimal DROP FOREIGN KEY FK_54409E5882D40A1F');
        $this->addSql('ALTER TABLE product_values_decimal DROP FOREIGN KEY FK_54409E584584665A');
        $this->addSql('ALTER TABLE product_values_decimal DROP FOREIGN KEY FK_54409E58B6E62EFA');
        $this->addSql('ALTER TABLE product_values_int DROP FOREIGN KEY FK_678305BC82D40A1F');
        $this->addSql('ALTER TABLE product_values_int DROP FOREIGN KEY FK_678305BC4584665A');
        $this->addSql('ALTER TABLE product_values_int DROP FOREIGN KEY FK_678305BCB6E62EFA');
        $this->addSql('ALTER TABLE product_values_option DROP FOREIGN KEY FK_3C23F9B882D40A1F');
        $this->addSql('ALTER TABLE product_values_option DROP FOREIGN KEY FK_3C23F9B84584665A');
        $this->addSql('ALTER TABLE product_values_option DROP FOREIGN KEY FK_3C23F9B8B6E62EFA');
        $this->addSql('ALTER TABLE product_values_option DROP FOREIGN KEY FK_3C23F9B8A7C41D6F');
        $this->addSql('ALTER TABLE product_values_text DROP FOREIGN KEY FK_454909A582D40A1F');
        $this->addSql('ALTER TABLE product_values_text DROP FOREIGN KEY FK_454909A54584665A');
        $this->addSql('ALTER TABLE product_values_text DROP FOREIGN KEY FK_454909A5B6E62EFA');
        $this->addSql('ALTER TABLE product_values_varchar DROP FOREIGN KEY FK_F169F07782D40A1F');
        $this->addSql('ALTER TABLE product_values_varchar DROP FOREIGN KEY FK_F169F0774584665A');
        $this->addSql('ALTER TABLE product_values_varchar DROP FOREIGN KEY FK_F169F077B6E62EFA');
        $this->addSql('DROP TABLE product_attribute_group_items');
        $this->addSql('DROP TABLE product_attribute_groups');
        $this->addSql('DROP TABLE product_attribute_options');
        $this->addSql('DROP TABLE product_attribute_sets');
        $this->addSql('DROP TABLE product_attributes');
        $this->addSql('DROP TABLE product_values_datetime');
        $this->addSql('DROP TABLE product_values_decimal');
        $this->addSql('DROP TABLE product_values_int');
        $this->addSql('DROP TABLE product_values_option');
        $this->addSql('DROP TABLE product_values_text');
        $this->addSql('DROP TABLE product_values_varchar');
    }
}
