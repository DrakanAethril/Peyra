<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Budgets (5.3b) : hypothèses de trésorerie et des prévisionnels, des écarts et du suivi du réalisé,
 * ajoutées en deux temps (la table porte déjà des budgets).
 */
final class Version20261128221943 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Budgets (5.3b) : trésorerie, prévisionnels, écarts, suivi du réalisé';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE budget ADD finance JSON DEFAULT NULL, ADD variances JSON DEFAULT NULL, ADD tracking JSON DEFAULT NULL');
        $this->addSql('UPDATE budget SET finance = \'{}\', variances = \'{}\', tracking = \'[]\' WHERE finance IS NULL');
        $this->addSql('ALTER TABLE budget MODIFY finance JSON NOT NULL, MODIFY variances JSON NOT NULL, MODIFY tracking JSON NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE budget DROP finance, DROP variances, DROP tracking');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
