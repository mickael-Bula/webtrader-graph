<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Provenance de chaque cotation : Yahoo (cotations existantes) ou Euronext.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE quote ADD source VARCHAR(20) DEFAULT 'yahoo' NOT NULL");
        $this->addSql("ALTER TABLE quote ADD CONSTRAINT chk_quote_source CHECK (source IN ('yahoo', 'euronext'))");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE quote DROP CONSTRAINT chk_quote_source');
        $this->addSql('ALTER TABLE quote DROP source');
    }
}
