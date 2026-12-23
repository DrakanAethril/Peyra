<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223141738 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Emporter le dossier : l’archive d’une personne (étape 6.4a)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE dossier_take_away (id INT AUTO_INCREMENT NOT NULL, state VARCHAR(16) NOT NULL, token VARCHAR(32) NOT NULL, requested_at DATETIME NOT NULL, attempts INT NOT NULL, files_done INT DEFAULT NULL, files_total INT DEFAULT NULL, failure VARCHAR(255) DEFAULT NULL, file_key VARCHAR(120) DEFAULT NULL, file_size BIGINT DEFAULT NULL, read_at DATETIME DEFAULT NULL, dossier_date DATE DEFAULT NULL, prepared_at DATETIME DEFAULT NULL, missing_files INT DEFAULT NULL, dossier_id INT NOT NULL, person_id INT NOT NULL, INDEX idx_dossier_take_away_state (state, requested_at), UNIQUE INDEX uniq_dossier_take_away_person (dossier_id, person_id), INDEX IDX_759E210E611C0C56 (dossier_id), INDEX IDX_759E210E217BBB47 (person_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE dossier_take_away ADD CONSTRAINT FK_759E210E611C0C56 FOREIGN KEY (dossier_id) REFERENCES dossier (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE dossier_take_away ADD CONSTRAINT FK_759E210E217BBB47 FOREIGN KEY (person_id) REFERENCES user_account (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE dossier_take_away');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
