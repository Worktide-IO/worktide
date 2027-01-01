<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'E1: archived PDF of posted business documents';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE business_documents ADD pdf_path VARCHAR(255) DEFAULT NULL, ADD pdf_checksum VARCHAR(64) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE business_documents DROP pdf_path, DROP pdf_checksum');
    }
}
