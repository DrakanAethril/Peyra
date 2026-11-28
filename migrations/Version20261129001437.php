<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Investissement et financement (5.5) : les hypothèses d'une étude — projet, emprunt, crédit-bail,
 * plan de financement — et les réponses de l'étudiant au niveau « Aucun filet ».
 */
final class Version20261129001437 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Investissement et financement (5.5) : hypothèses des études';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE investment_study (id INT AUTO_INCREMENT NOT NULL, label VARCHAR(80) NOT NULL, project JSON NOT NULL, financing JSON NOT NULL, answers JSON NOT NULL, comment LONGTEXT NOT NULL, dossier_id INT NOT NULL, INDEX IDX_89BCA1BD611C0C56 (dossier_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE investment_study ADD CONSTRAINT FK_INVESTMENT_STUDY_DOSSIER FOREIGN KEY (dossier_id) REFERENCES dossier (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE investment_study DROP FOREIGN KEY FK_INVESTMENT_STUDY_DOSSIER');
        $this->addSql('DROP TABLE investment_study');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
