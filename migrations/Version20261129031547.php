<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Travaux d'inventaire (3.5) : les hypothèses de chaque cycle d'un exercice — régularisations,
 * stocks, créances, titres, provisions, écarts de conversion, emprunts.
 */
final class Version20261129031547 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Travaux d’inventaire (3.5) : hypothèses des cycles par exercice';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE inventory_work (id INT AUTO_INCREMENT NOT NULL, kind VARCHAR(16) NOT NULL, hypotheses JSON NOT NULL, exercise_id INT NOT NULL, dossier_id INT NOT NULL, UNIQUE INDEX uniq_inventory_work (dossier_id, exercise_id, kind), INDEX IDX_19E8A7AEE934951A (exercise_id), INDEX IDX_19E8A7AE611C0C56 (dossier_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE inventory_work ADD CONSTRAINT FK_19E8A7AEE934951A FOREIGN KEY (exercise_id) REFERENCES exercise (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE inventory_work ADD CONSTRAINT FK_19E8A7AE611C0C56 FOREIGN KEY (dossier_id) REFERENCES dossier (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE inventory_work DROP FOREIGN KEY FK_19E8A7AEE934951A');
        $this->addSql('ALTER TABLE inventory_work DROP FOREIGN KEY FK_19E8A7AE611C0C56');
        $this->addSql('DROP TABLE inventory_work');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
