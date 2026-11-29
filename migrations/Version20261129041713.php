<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Impôt sur les sociétés (3.7a) : par exercice, les lignes saisies du 2058-A et du 2058-C, les
 * déficits reportés, la condition de capital des PME et l'impôt de référence des acomptes.
 */
final class Version20261129041713 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Impôt sur les sociétés (3.7a) : déclaration par exercice';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE corporate_tax_return (id INT AUTO_INCREMENT NOT NULL, entered_lines JSON NOT NULL, carried_forward INT DEFAULT NULL, sme_capital TINYINT NOT NULL, reference_tax INT DEFAULT NULL, reference_tax_before INT DEFAULT NULL, exercise_id INT NOT NULL, dossier_id INT NOT NULL, UNIQUE INDEX uniq_corporate_tax_return (dossier_id, exercise_id), INDEX IDX_2EF4EDF5E934951A (exercise_id), INDEX IDX_2EF4EDF5611C0C56 (dossier_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE corporate_tax_return ADD CONSTRAINT FK_2EF4EDF5E934951A FOREIGN KEY (exercise_id) REFERENCES exercise (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE corporate_tax_return ADD CONSTRAINT FK_2EF4EDF5611C0C56 FOREIGN KEY (dossier_id) REFERENCES dossier (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE corporate_tax_return DROP FOREIGN KEY FK_2EF4EDF5E934951A');
        $this->addSql('ALTER TABLE corporate_tax_return DROP FOREIGN KEY FK_2EF4EDF5611C0C56');
        $this->addSql('DROP TABLE corporate_tax_return');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
