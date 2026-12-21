<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261221120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Taille d\'une ligne au choix : montant fixe (plans existants) ou pourcentage du portefeuille.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE trading_plan ADD position_sizing VARCHAR(10) DEFAULT 'fixed' NOT NULL");
        $this->addSql("ALTER TABLE trading_plan ADD position_size_percent NUMERIC(5, 2) DEFAULT '5.00' NOT NULL");
        $this->addSql('ALTER TABLE trading_plan ALTER position_size DROP NOT NULL');
        $this->addSql("ALTER TABLE trading_plan ADD CONSTRAINT chk_trading_plan_position_sizing CHECK (position_sizing IN ('fixed', 'percent'))");
        $this->addSql("ALTER TABLE trading_plan ADD CONSTRAINT chk_trading_plan_position_size_required CHECK (position_sizing <> 'fixed' OR position_size IS NOT NULL)");
        $this->addSql('ALTER TABLE trading_plan ADD CONSTRAINT chk_trading_plan_position_size_percent CHECK (position_size_percent > 0 AND position_size_percent <= 100)');
    }

    public function down(Schema $schema): void
    {
        // Échoue si un plan en mode pourcentage n'a pas de montant fixe : lui en donner un avant de revenir en arrière
        $this->addSql('ALTER TABLE trading_plan DROP CONSTRAINT chk_trading_plan_position_size_percent');
        $this->addSql('ALTER TABLE trading_plan DROP CONSTRAINT chk_trading_plan_position_size_required');
        $this->addSql('ALTER TABLE trading_plan DROP CONSTRAINT chk_trading_plan_position_sizing');
        $this->addSql('ALTER TABLE trading_plan ALTER position_size SET NOT NULL');
        $this->addSql('ALTER TABLE trading_plan DROP position_size_percent');
        $this->addSql('ALTER TABLE trading_plan DROP position_sizing');
    }
}
