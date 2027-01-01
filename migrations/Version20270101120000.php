<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Nouveaux types d\'instruments : matière première (or, pétrole) et devise (EUR/USD).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE instrument DROP CONSTRAINT chk_instrument_type');
        $this->addSql("ALTER TABLE instrument ADD CONSTRAINT chk_instrument_type CHECK (type IN ('index', 'etf', 'stock', 'commodity', 'currency'))");
    }

    /**
     * Échoue s'il reste des matières premières ou des devises : leurs cours ne sont pas supprimés sans le dire.
     */
    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE instrument DROP CONSTRAINT chk_instrument_type');
        $this->addSql("ALTER TABLE instrument ADD CONSTRAINT chk_instrument_type CHECK (type IN ('index', 'etf', 'stock'))");
    }
}
