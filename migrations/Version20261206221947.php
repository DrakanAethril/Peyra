<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206221947 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Conventions collectives : la convention de l’établissement de la paie et le niveau des conditions du contrat (vides pour tout dossier existant)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE employment_terms ADD agreement_level VARCHAR(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE payroll_establishment ADD agreement_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE payroll_establishment ADD CONSTRAINT FK_C050E9A124890B2B FOREIGN KEY (agreement_id) REFERENCES collective_agreement (id) ON DELETE RESTRICT');
        $this->addSql('CREATE INDEX IDX_C050E9A124890B2B ON payroll_establishment (agreement_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE payroll_establishment DROP FOREIGN KEY FK_C050E9A124890B2B');
        $this->addSql('DROP INDEX IDX_C050E9A124890B2B ON payroll_establishment');
        $this->addSql('ALTER TABLE payroll_establishment DROP COLUMN agreement_id');
        $this->addSql('ALTER TABLE employment_terms DROP COLUMN agreement_level');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
