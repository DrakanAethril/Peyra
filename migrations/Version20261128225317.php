<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Analyse financière (5.4a) : les retraitements d'un dossier et les réponses de l'étudiant au niveau
 * « Aucun filet », une analyse par dossier.
 */
final class Version20261128225317 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Analyse financière (5.4a) : retraitements et réponses';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE financial_analysis (id INT AUTO_INCREMENT NOT NULL, retreatments JSON NOT NULL, answers JSON NOT NULL, dossier_id INT NOT NULL, UNIQUE INDEX uniq_financial_analysis_dossier (dossier_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE financial_analysis ADD CONSTRAINT FK_AD068C34611C0C56 FOREIGN KEY (dossier_id) REFERENCES dossier (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE financial_analysis DROP FOREIGN KEY FK_AD068C34611C0C56');
        $this->addSql('DROP TABLE financial_analysis');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
