<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Analyse financière (5.4b) : le commentaire structuré de l'étudiant, un texte par rubrique (colonne
 * facultative : une analyse existante n'en a pas).
 */
final class Version20261128230147 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Analyse financière (5.4b) : commentaire structuré';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE financial_analysis ADD comments JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE financial_analysis DROP comments');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
