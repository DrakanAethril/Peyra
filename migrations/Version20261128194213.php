<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Coûts partiels (5.2b) : les hypothèses partielles d'une étude de coûts. Colonne obligatoire sur une
 * table peuplée, en deux temps : ajoutée vide, remplie, puis rendue obligatoire.
 */
final class Version20261128194213 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Coûts partiels (5.2b) : hypothèses partielles des études de coûts';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE cost_study ADD partial JSON DEFAULT NULL');
        $this->addSql('UPDATE cost_study SET partial = \'{"centres": {}, "products": {}}\' WHERE partial IS NULL');
        $this->addSql('ALTER TABLE cost_study MODIFY partial JSON NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE cost_study DROP partial');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
