<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261212120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Accepte au journal l\'action cash_movement (apports et retraits).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE log_entry DROP CONSTRAINT chk_log_entry_action');
        $this->addSql("ALTER TABLE log_entry ADD CONSTRAINT chk_log_entry_action CHECK (action IN ('pending_order_create', 'buy', 'sell', 'trailing_adjustment', 'position_cleanup', 'setup', 'cash_movement'))");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE log_entry DROP CONSTRAINT chk_log_entry_action');
        $this->addSql("ALTER TABLE log_entry ADD CONSTRAINT chk_log_entry_action CHECK (action IN ('pending_order_create', 'buy', 'sell', 'trailing_adjustment', 'position_cleanup', 'setup'))");
    }
}
