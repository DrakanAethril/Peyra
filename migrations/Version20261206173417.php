<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206173417 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Corrigé d’une mission : la facture électronique (factures, statuts, e-reportings) et son état de départ';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mission_answer_key ADD einvoicing_baseline JSON DEFAULT NULL, ADD einvoicing JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mission_answer_key DROP einvoicing_baseline, DROP einvoicing');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
