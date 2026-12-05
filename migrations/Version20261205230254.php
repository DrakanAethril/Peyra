<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Mission réalisée sur Sage, dépôts Sage et correspondances imposées (étape 8.3). */
final class Version20261205230254 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Missions sur Sage : outil de la mission, dépôts Sage, correspondances';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE sage_deposit (id INT AUTO_INCREMENT NOT NULL, file_name VARCHAR(255) NOT NULL, payload MEDIUMTEXT NOT NULL, sha256 VARCHAR(64) NOT NULL, deposited_at DATETIME NOT NULL, late TINYINT NOT NULL, state VARCHAR(16) NOT NULL, failure VARCHAR(500) DEFAULT NULL, report JSON NOT NULL, made_at DATETIME DEFAULT NULL, assignment_id INT NOT NULL, copy_id INT NOT NULL, deposit_dossier_id INT DEFAULT NULL, deposited_by_id INT NOT NULL, INDEX idx_sage_deposit_state (state), INDEX IDX_1825A45CD19302F8 (assignment_id), INDEX IDX_1825A45CA8752772 (copy_id), INDEX IDX_1825A45C9417EF9F (deposit_dossier_id), INDEX IDX_1825A45C664F6F5D (deposited_by_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE sage_mission_correspondence (id INT AUTO_INCREMENT NOT NULL, kind VARCHAR(16) NOT NULL, code VARCHAR(64) NOT NULL, target VARCHAR(64) NOT NULL, decided_at DATETIME NOT NULL, mission_id INT NOT NULL, decided_by_id INT NOT NULL, UNIQUE INDEX uniq_sage_mission_correspondence (mission_id, kind, code), INDEX IDX_822FAEABBE6CAE90 (mission_id), INDEX IDX_822FAEABE26B496B (decided_by_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE sage_deposit ADD CONSTRAINT FK_1825A45CD19302F8 FOREIGN KEY (assignment_id) REFERENCES mission_assignment (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE sage_deposit ADD CONSTRAINT FK_1825A45CA8752772 FOREIGN KEY (copy_id) REFERENCES dossier (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE sage_deposit ADD CONSTRAINT FK_1825A45C9417EF9F FOREIGN KEY (deposit_dossier_id) REFERENCES dossier (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE sage_deposit ADD CONSTRAINT FK_1825A45C664F6F5D FOREIGN KEY (deposited_by_id) REFERENCES user_account (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE sage_mission_correspondence ADD CONSTRAINT FK_822FAEABBE6CAE90 FOREIGN KEY (mission_id) REFERENCES mission (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE sage_mission_correspondence ADD CONSTRAINT FK_822FAEABE26B496B FOREIGN KEY (decided_by_id) REFERENCES user_account (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE mission ADD tool VARCHAR(8) DEFAULT \'peyra\' NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sage_deposit DROP FOREIGN KEY FK_1825A45CD19302F8');
        $this->addSql('ALTER TABLE sage_deposit DROP FOREIGN KEY FK_1825A45CA8752772');
        $this->addSql('ALTER TABLE sage_deposit DROP FOREIGN KEY FK_1825A45C9417EF9F');
        $this->addSql('ALTER TABLE sage_deposit DROP FOREIGN KEY FK_1825A45C664F6F5D');
        $this->addSql('ALTER TABLE sage_mission_correspondence DROP FOREIGN KEY FK_822FAEABBE6CAE90');
        $this->addSql('ALTER TABLE sage_mission_correspondence DROP FOREIGN KEY FK_822FAEABE26B496B');
        $this->addSql('DROP TABLE sage_deposit');
        $this->addSql('DROP TABLE sage_mission_correspondence');
        $this->addSql('ALTER TABLE mission DROP tool');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
