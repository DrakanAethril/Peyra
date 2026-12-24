<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224131743 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Forfait annuel en jours des conditions d’un salarié (étape 9E.5)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE employment_terms ADD forfait_days SMALLINT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE employment_terms DROP forfait_days');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
