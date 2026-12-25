<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225002417 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Terme initial, ou période minimale, d’un CDD (étape 14.1)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE employee ADD contract_initial_term DATE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE employee DROP contract_initial_term');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
