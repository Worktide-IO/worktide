<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** ERP E2: archived e-invoice (XRechnung) per document, Leitweg-ID per customer. */
final class Version20270101200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'ERP E2: business_documents.einvoice_path/einvoice_checksum, customers.leitweg_id';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE business_documents ADD einvoice_path VARCHAR(255) DEFAULT NULL, ADD einvoice_checksum VARCHAR(64) DEFAULT NULL');
        $this->addSql('ALTER TABLE customers ADD leitweg_id VARCHAR(46) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE business_documents DROP einvoice_path, DROP einvoice_checksum');
        $this->addSql('ALTER TABLE customers DROP leitweg_id');
    }
}
