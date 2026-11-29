<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Classe de test : une classe dont les étudiants sont des comptes fictifs créés par Peyra.
 */
final class Version20261129120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Classe de test';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE school_class ADD test TINYINT(1) DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE school_class DROP test');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
