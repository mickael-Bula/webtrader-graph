<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206221845 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Renomme cac_buy_limit et cac_sell_target de line en underlying_*, le sous-jacent n\'étant pas toujours le CAC.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE line RENAME COLUMN cac_buy_limit TO underlying_buy_limit');
        $this->addSql('ALTER TABLE line RENAME COLUMN cac_sell_target TO underlying_sell_target');
        $this->addSql('ALTER TABLE line RENAME CONSTRAINT chk_line_cac_buy_limit TO chk_line_underlying_buy_limit');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE line RENAME CONSTRAINT chk_line_underlying_buy_limit TO chk_line_cac_buy_limit');
        $this->addSql('ALTER TABLE line RENAME COLUMN underlying_sell_target TO cac_sell_target');
        $this->addSql('ALTER TABLE line RENAME COLUMN underlying_buy_limit TO cac_buy_limit');
    }
}
