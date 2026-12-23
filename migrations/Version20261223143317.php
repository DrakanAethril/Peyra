<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223143317 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Conditions du contrat : la modalité de durée du travail de la convention (étape 9C.1)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE employment_terms ADD working_time_modality VARCHAR(16) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE employment_terms DROP working_time_modality');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
