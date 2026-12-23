<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223190826 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Missions de la bibliothèque commune et préparation des dossiers d’une mission (étape 12.4)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE dossier ADD delivered_as VARCHAR(80) DEFAULT NULL');
        $this->addSql('ALTER TABLE mission ADD delivered_as VARCHAR(120) DEFAULT NULL, ADD prelude JSON DEFAULT NULL, CHANGE author_id author_id INT DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_9067F23C88DEA478 ON mission (delivered_as)');
        $this->addSql('CREATE TABLE mission_preparation (id INT AUTO_INCREMENT NOT NULL, state VARCHAR(16) NOT NULL, reason LONGTEXT DEFAULT NULL, asked_at DATETIME NOT NULL, finished_at DATETIME DEFAULT NULL, assignment_id INT NOT NULL, dossier_id INT NOT NULL, INDEX idx_mission_preparation_state (state), UNIQUE INDEX uniq_mission_preparation (assignment_id, dossier_id), INDEX IDX_9E6FE015D19302F8 (assignment_id), INDEX IDX_9E6FE015611C0C56 (dossier_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE mission_preparation ADD CONSTRAINT FK_9E6FE015D19302F8 FOREIGN KEY (assignment_id) REFERENCES mission_assignment (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE mission_preparation ADD CONSTRAINT FK_9E6FE015611C0C56 FOREIGN KEY (dossier_id) REFERENCES dossier (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        // The common library's missions have no author: they go before the column asks for one again.
        $this->addSql('DROP TABLE mission_preparation');
        $this->addSql('DELETE FROM mission WHERE author_id IS NULL');
        $this->addSql('DROP INDEX UNIQ_9067F23C88DEA478 ON mission');
        $this->addSql('ALTER TABLE mission DROP delivered_as, DROP prelude, CHANGE author_id author_id INT NOT NULL');
        $this->addSql('ALTER TABLE dossier DROP delivered_as');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
