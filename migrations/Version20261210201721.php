<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210201721 extends AbstractMigration
{
    public function getDescription(): string
    {
        return "Ajoute à line l'ordre saisi chez le courtier (limite et quantité) ; expires_at devient sa date de validité.";
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE line ADD placed_vehicle_limit NUMERIC(14, 4) DEFAULT NULL');
        $this->addSql('ALTER TABLE line ADD placed_quantity INT DEFAULT NULL');
        $this->addSql('ALTER TABLE line ADD CONSTRAINT chk_line_placed_vehicle_limit CHECK (placed_vehicle_limit > 0)');
        $this->addSql('ALTER TABLE line ADD CONSTRAINT chk_line_placed_quantity CHECK (placed_quantity > 0)');
        $this->addSql('ALTER TABLE line ADD CONSTRAINT chk_line_placement CHECK ((placed_vehicle_limit IS NULL) = (placed_quantity IS NULL))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE line DROP CONSTRAINT chk_line_placement');
        $this->addSql('ALTER TABLE line DROP CONSTRAINT chk_line_placed_quantity');
        $this->addSql('ALTER TABLE line DROP CONSTRAINT chk_line_placed_vehicle_limit');
        $this->addSql('ALTER TABLE line DROP placed_vehicle_limit');
        $this->addSql('ALTER TABLE line DROP placed_quantity');
    }
}
