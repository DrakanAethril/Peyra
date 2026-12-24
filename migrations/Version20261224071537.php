<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224071537 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Date de relevé des valeurs réglementaires d’un dossier ; les dossiers existants gardent celles du 30/11/2026 (étape 9D.5b)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE dossier ADD regulatory_as_of DATE DEFAULT NULL');
        // Every dossier there is, restore points, answer keys and templates being distributed included: their missions and answer
        // keys were calculated before the decree of 25/11/2026 (minimum wage of 01/12/2026).
        $this->addSql("UPDATE dossier SET regulatory_as_of = '2026-11-30'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE dossier DROP regulatory_as_of');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
