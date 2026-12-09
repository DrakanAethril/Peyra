<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209163527 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Constructions « Avec Claude » : la copie d’un modèle qu’une construction prolonge, lue à sa création (étape 10.10b)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE dossier_build ADD base JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE dossier_build DROP base');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
