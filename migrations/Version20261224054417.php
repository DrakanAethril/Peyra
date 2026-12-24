<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224054417 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Contrat saisonnier d’un CDD, et les mois des saisons précédentes (étape 9D.4)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE employee ADD season_months_before SMALLINT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE employee DROP season_months_before');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
