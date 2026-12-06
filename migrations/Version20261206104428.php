<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Facture électronique : le greffe du RCS et l'IBAN des encaissements sur la fiche société (étape 6.3b). */
final class Version20261206104428 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Fiche société : greffe du RCS et IBAN des encaissements';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE dossier ADD company_rcs_city VARCHAR(80) DEFAULT NULL, ADD company_iban VARCHAR(34) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE dossier DROP company_rcs_city, DROP company_iban');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
