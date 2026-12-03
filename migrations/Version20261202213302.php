<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Sortie du salarié (étape 4.8a) : qualification (faute grave ou lourde, rupture anticipée à l'initiative
 * de l'employeur), préavis non effectué payé à compter d'un jour, salarié en droit à pension (rupture
 * conventionnelle).
 */
final class Version20261202213302 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Sortie du salarié : qualification, préavis non effectué, droit à pension';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE employee ADD exit_ground VARCHAR(30) DEFAULT NULL, ADD exit_notice_waived_from DATE DEFAULT NULL, ADD exit_pension_entitled TINYINT(1) DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE employee DROP exit_ground, DROP exit_notice_waived_from, DROP exit_pension_entitled');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
