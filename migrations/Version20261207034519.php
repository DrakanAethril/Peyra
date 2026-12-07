<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207034519 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Correction comparée de la paie : les salariés du dossier du corrigé à son départ et ceux qu’il a changés (vides pour tout corrigé existant)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mission_answer_key ADD payroll_baseline JSON DEFAULT NULL, ADD payroll JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mission_answer_key DROP payroll_baseline, DROP payroll');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
