<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209212347 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Construction « Avec Claude » : les échecs d’impression d’un morceau comptés (étape 10.R2)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE dossier_build_chunk ADD print_failures INT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE dossier_build_chunk DROP print_failures');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
