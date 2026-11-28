<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Budgets (5.3a) : les hypothèses d'un budget — prévision des ventes, produits, matières — et les
 * réponses de l'étudiant au niveau « Aucun filet ».
 */
final class Version20261128212617 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Budgets (5.3a) : hypothèses des budgets';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE budget (id INT AUTO_INCREMENT NOT NULL, label VARCHAR(80) NOT NULL, first_month DATE NOT NULL, months SMALLINT NOT NULL, forecast JSON NOT NULL, products JSON NOT NULL, materials JSON NOT NULL, answers JSON NOT NULL, comment LONGTEXT NOT NULL, dossier_id INT NOT NULL, INDEX IDX_73F2F77B611C0C56 (dossier_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE budget ADD CONSTRAINT FK_73F2F77B611C0C56 FOREIGN KEY (dossier_id) REFERENCES dossier (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE budget DROP FOREIGN KEY FK_73F2F77B611C0C56');
        $this->addSql('DROP TABLE budget');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
