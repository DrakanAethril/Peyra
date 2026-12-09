<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209183217 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Construction « Avec Claude » : les refus de morceaux notés (étape 10.13)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE dossier_build ADD refusals JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE dossier_build DROP refusals');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
