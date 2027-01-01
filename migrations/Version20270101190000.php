<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'ERP E1: business_documents.prepaid_at / prepaid_via (invoice paid in advance)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE business_documents ADD prepaid_at DATE DEFAULT NULL, ADD prepaid_via VARCHAR(60) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE business_documents DROP prepaid_at, DROP prepaid_via');
    }
}
