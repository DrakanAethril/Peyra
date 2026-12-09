<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209151843 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Constructions « Avec Claude » : ce que l’installation d’un morceau laisse aux suivants et l’impression qu’il attend (étape 10.7)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE dossier_build_chunk ADD installation JSON DEFAULT NULL, ADD print_requested_at DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE dossier_build_chunk DROP installation, DROP print_requested_at');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
