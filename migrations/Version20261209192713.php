<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209192713 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Missions construites : le document de la mission gardé pour le don (étape 10.16a)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mission ADD built JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mission DROP built');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
