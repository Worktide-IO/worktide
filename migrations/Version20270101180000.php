<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'ERP E1: business_documents.sent_at (last mail dispatch)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE business_documents ADD sent_at DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE business_documents DROP sent_at');
    }
}
