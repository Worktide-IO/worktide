<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20270108000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'ERP E5c: business_documents.warehouse';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE business_documents ADD warehouse_id BINARY(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE business_documents ADD CONSTRAINT FK_BBD474F75080ECDE FOREIGN KEY (warehouse_id) REFERENCES warehouses (id) ON DELETE RESTRICT');
        $this->addSql('CREATE INDEX IDX_BBD474F75080ECDE ON business_documents (warehouse_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE business_documents DROP FOREIGN KEY FK_BBD474F75080ECDE');
        $this->addSql('DROP INDEX IDX_BBD474F75080ECDE ON business_documents');
        $this->addSql('ALTER TABLE business_documents DROP warehouse_id');
    }
}
