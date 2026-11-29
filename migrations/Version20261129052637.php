<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Liasse fiscale (3.7b) : les cases saisies de la liasse sur la déclaration de l'exercice, et la liasse
 * déposée sur le portail simulé (accusé, valeurs gelées).
 */
final class Version20261129052637 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Liasse fiscale (3.7b) : cases saisies, dépôt sur le portail';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE liasse_filing (id INT AUTO_INCREMENT NOT NULL, number VARCHAR(20) NOT NULL, filed_on DATE NOT NULL, declared JSON NOT NULL, notes JSON NOT NULL, exercise_id INT NOT NULL, dossier_id INT NOT NULL, UNIQUE INDEX uniq_liasse_filing_exercise (dossier_id, exercise_id), UNIQUE INDEX uniq_liasse_filing_number (dossier_id, number), INDEX IDX_728B3FF1E934951A (exercise_id), INDEX IDX_728B3FF1611C0C56 (dossier_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE liasse_filing ADD CONSTRAINT FK_728B3FF1E934951A FOREIGN KEY (exercise_id) REFERENCES exercise (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE liasse_filing ADD CONSTRAINT FK_728B3FF1611C0C56 FOREIGN KEY (dossier_id) REFERENCES dossier (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE corporate_tax_return ADD liasse_lines JSON DEFAULT NULL');
        $this->addSql("UPDATE corporate_tax_return SET liasse_lines = '[]'");
        $this->addSql('ALTER TABLE corporate_tax_return MODIFY liasse_lines JSON NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE liasse_filing DROP FOREIGN KEY FK_728B3FF1E934951A');
        $this->addSql('ALTER TABLE liasse_filing DROP FOREIGN KEY FK_728B3FF1611C0C56');
        $this->addSql('DROP TABLE liasse_filing');
        $this->addSql('ALTER TABLE corporate_tax_return DROP liasse_lines');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
