<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Suivi en direct (2.10) : activité de l'étudiant sur la mission, commentaires de l'enseignant, pièces envoyées à la classe. */
final class Version20261128174213 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Suivi en direct (2.10) : activité, commentaires, pièces envoyées';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE piece_dispatch (id INT AUTO_INCREMENT NOT NULL, source_document_id INT NOT NULL, label VARCHAR(255) NOT NULL, sent_at DATETIME NOT NULL, pending JSON NOT NULL, delivered INT NOT NULL, skipped INT NOT NULL, failures JSON NOT NULL, distribution_id INT NOT NULL, sent_by_id INT NOT NULL, INDEX IDX_B26009B56EB6DDB5 (distribution_id), INDEX IDX_B26009B5A45BB98C (sent_by_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE mission_comment (id INT AUTO_INCREMENT NOT NULL, body LONGTEXT NOT NULL, posted_at DATETIME NOT NULL, assignment_id INT NOT NULL, dossier_id INT NOT NULL, author_id INT NOT NULL, INDEX idx_mission_comment_dossier (assignment_id, dossier_id), INDEX IDX_548C621D19302F8 (assignment_id), INDEX IDX_548C621611C0C56 (dossier_id), INDEX IDX_548C621F675F31B (author_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE piece_dispatch ADD CONSTRAINT FK_B26009B56EB6DDB5 FOREIGN KEY (distribution_id) REFERENCES distribution (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE piece_dispatch ADD CONSTRAINT FK_B26009B5A45BB98C FOREIGN KEY (sent_by_id) REFERENCES user_account (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE mission_comment ADD CONSTRAINT FK_548C621D19302F8 FOREIGN KEY (assignment_id) REFERENCES mission_assignment (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE mission_comment ADD CONSTRAINT FK_548C621611C0C56 FOREIGN KEY (dossier_id) REFERENCES dossier (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE mission_comment ADD CONSTRAINT FK_548C621F675F31B FOREIGN KEY (author_id) REFERENCES user_account (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE mission_progress ADD last_active_at DATETIME DEFAULT NULL, ADD active_since DATETIME DEFAULT NULL, ADD progressed_at DATETIME DEFAULT NULL, ADD done_count SMALLINT NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE piece_dispatch DROP FOREIGN KEY FK_B26009B56EB6DDB5');
        $this->addSql('ALTER TABLE piece_dispatch DROP FOREIGN KEY FK_B26009B5A45BB98C');
        $this->addSql('ALTER TABLE mission_comment DROP FOREIGN KEY FK_548C621D19302F8');
        $this->addSql('ALTER TABLE mission_comment DROP FOREIGN KEY FK_548C621611C0C56');
        $this->addSql('ALTER TABLE mission_comment DROP FOREIGN KEY FK_548C621F675F31B');
        $this->addSql('DROP TABLE piece_dispatch');
        $this->addSql('DROP TABLE mission_comment');
        $this->addSql('ALTER TABLE mission_progress DROP last_active_at, DROP active_since, DROP progressed_at, DROP done_count');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
