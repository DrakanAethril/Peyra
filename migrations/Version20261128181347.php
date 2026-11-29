<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Correction comparée (2.11b) : départ de mission par dossier, positionnement décidé, publication. */
final class Version20261128181347 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Correction comparée (2.11b) : départ de mission, positionnement, publication';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE mission_assessment (id INT AUTO_INCREMENT NOT NULL, levels JSON NOT NULL, comment LONGTEXT NOT NULL, decided_at DATETIME NOT NULL, assignment_id INT NOT NULL, dossier_id INT NOT NULL, decided_by_id INT NOT NULL, UNIQUE INDEX uniq_mission_assessment (assignment_id, dossier_id), INDEX IDX_B55210EBD19302F8 (assignment_id), INDEX IDX_B55210EB611C0C56 (dossier_id), INDEX IDX_B55210EBE26B496B (decided_by_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE mission_start (id INT AUTO_INCREMENT NOT NULL, entries JSON NOT NULL, handled_pieces JSON NOT NULL, taken_at DATETIME NOT NULL, assignment_id INT NOT NULL, dossier_id INT NOT NULL, UNIQUE INDEX uniq_mission_start (assignment_id, dossier_id), INDEX IDX_FEF0AB2D19302F8 (assignment_id), INDEX IDX_FEF0AB2611C0C56 (dossier_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE mission_assessment ADD CONSTRAINT FK_B55210EBD19302F8 FOREIGN KEY (assignment_id) REFERENCES mission_assignment (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE mission_assessment ADD CONSTRAINT FK_B55210EB611C0C56 FOREIGN KEY (dossier_id) REFERENCES dossier (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE mission_assessment ADD CONSTRAINT FK_B55210EBE26B496B FOREIGN KEY (decided_by_id) REFERENCES user_account (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE mission_start ADD CONSTRAINT FK_FEF0AB2D19302F8 FOREIGN KEY (assignment_id) REFERENCES mission_assignment (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE mission_start ADD CONSTRAINT FK_FEF0AB2611C0C56 FOREIGN KEY (dossier_id) REFERENCES dossier (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE mission_assignment ADD correction_published_at DATETIME DEFAULT NULL, ADD correction_published_by_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE mission_assignment ADD CONSTRAINT FK_72C56921A6E0E972 FOREIGN KEY (correction_published_by_id) REFERENCES user_account (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_72C56921A6E0E972 ON mission_assignment (correction_published_by_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mission_assessment DROP FOREIGN KEY FK_B55210EBD19302F8');
        $this->addSql('ALTER TABLE mission_assessment DROP FOREIGN KEY FK_B55210EB611C0C56');
        $this->addSql('ALTER TABLE mission_assessment DROP FOREIGN KEY FK_B55210EBE26B496B');
        $this->addSql('ALTER TABLE mission_start DROP FOREIGN KEY FK_FEF0AB2D19302F8');
        $this->addSql('ALTER TABLE mission_start DROP FOREIGN KEY FK_FEF0AB2611C0C56');
        $this->addSql('DROP TABLE mission_assessment');
        $this->addSql('DROP TABLE mission_start');
        $this->addSql('ALTER TABLE mission_assignment DROP FOREIGN KEY FK_72C56921A6E0E972');
        $this->addSql('DROP INDEX IDX_72C56921A6E0E972 ON mission_assignment');
        $this->addSql('ALTER TABLE mission_assignment DROP correction_published_at, DROP correction_published_by_id');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
